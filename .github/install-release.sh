#!/usr/bin/env bash
# Install exactly one release ZIP into a Moodle code directory and check what Moodle made of it (issue #33).
#   install-release.sh ZIP MOODLE_DIR fresh|upgrade
# MOODLE_DIR has config.php and the required plugins. "fresh" installs the site's database, "upgrade" runs
# the upgrade over the existing one. The plugin folder is replaced as a whole, as docs/OPERATION.md says.
#
# Green only when every step says so itself - each command's own exit code counts, none is swallowed:
#   - the ZIP has its checksum and its manifest, both written by tools/build_release.sh, and matches both;
#   - Moodle's installer or upgrade finishes, and a second upgrade finds nothing left to do;
#   - the plugin and each mode are installed in the version their own version.php in the package states;
#   - Moodle could compare the database with install.xml, and no table of this plugin differs. Differences
#     in other components' tables are listed, not blamed on this package;
#   - the installed files are the manifest's, no more and no fewer.
set -euo pipefail
die() { echo "::error::$1"; exit 1; }
[ "$#" = 3 ] || die "Aufruf: install-release.sh ZIP MOODLE_DIR fresh|upgrade"
zip="$(realpath "$1")"; moodle="$(realpath "$2")"; how="$3"
[ "$how" = fresh ] || [ "$how" = upgrade ] || die "Unbekannte Art: $how"
code="$moodle"; [ -d "$moodle/public/local" ] && code="$moodle/public"
manifest="${zip%.zip}.manifest.txt"
[ -s "$zip.sha256" ] || die "Zum Paket fehlt die Pruefsumme: $(basename "$zip").sha256"
[ -s "$manifest" ] || die "Zum Paket fehlt das Manifest: $(basename "$manifest")"
[ "$(awk '{print $2}' "$zip.sha256")" = "$(basename "$zip")" ] || die "Die Pruefsumme gehoert zu einer anderen Datei."
(cd "$(dirname "$zip")" && sha256sum -c --strict "$(basename "$zip").sha256") || die "Das Paket entspricht nicht seiner Pruefsumme."

plugin="$code/local/stackmathgame"
rm -rf "$plugin"
unzip -q "$zip" -d "$code/local"
files() { grep -v '^#' "$manifest"; }
(cd "$code/local" && files | sha256sum -c --strict --quiet) || die "Das Paket entspricht nicht seinem Manifest."
[ "$(find "$plugin" -type f | wc -l)" = "$(files | wc -l)" ] || die "Das Paket enthaelt Dateien ausserhalb des Manifests."
echo "Paket: Pruefsumme und Manifest stimmen ($(files | wc -l) Dateien)."

cd "$moodle"
log="$(mktemp)"; trap 'rm -f "$log"' EXIT
# Runs a Moodle command with its whole output in the log; its exit code decides.
step() {
    local what="$1" rc=0; shift
    "$@" > "$log" 2>&1 || rc=$?
    if [ "$rc" != 0 ]; then tail -40 "$log"; die "$what: Exit $rc"; fi
}
if [ "$how" = fresh ]; then
    step "Installation" php admin/cli/install_database.php --agree-license --adminpass="${SMG_ADMINPASS:?}" \
        --adminemail=ci@example.invalid --fullname=Release --shortname=release
else
    step "Upgrade" php admin/cli/upgrade.php --non-interactive --allow-unstable
fi
grep -E 'stackmathgame|completed' "$log" || true # Shown for information; the exit code above has decided.
step "Zweiter Upgradelauf" php admin/cli/upgrade.php --non-interactive --allow-unstable
echo "Zweiter Upgradelauf: $(tail -1 "$log")"
grep -q '^-->' "$log" && { cat "$log"; die "Der zweite Upgradelauf hatte noch etwas zu tun."; }

for source in "$plugin" "$plugin"/mode/*; do
    component="$(sed -n "s/^\$plugin->component *= *'\([a-z_]*\)';.*/\1/p" "$source/version.php")"
    want="$(sed -n 's/^\$plugin->version *= *\([0-9]*\);.*/\1/p' "$source/version.php")"
    [ -n "$component" ] && [ -n "$want" ] || die "Keine Komponente oder Version in ${source#"$code"/}/version.php"
    rc=0; have="$(php admin/cli/cfg.php --component="$component" --name=version 2>/dev/null)" || rc=$?
    [ "$rc" = 0 ] && [ -n "$have" ] || die "$component ist nicht installiert."
    [ "$have" = "$want" ] || die "$component: installiert ist $have, im Paket $want."
    echo "$component $have"
done

rc=0; php admin/cli/check_database_schema.php > "$log" 2>&1 || rc=$?
if [ "$rc" = 0 ]; then
    echo "Schema: die Datenbank entspricht install.xml."
else
    # The tool lists tables between lines of dashes, each with its differences as " * ..."; anything else -
    # a fatal error, no connection - is no comparison at all.
    if [ "$rc" != 1 ] || ! grep -q '^ \* ' "$log" || grep -vqE '^(-+|[a-z][a-z0-9_]*| \* .*)?$' "$log"; then
        tail -40 "$log"
        die "Das Datenbankschema konnte nicht geprueft werden (Exit $rc)."
    fi
    tables="$(grep -E '^[a-z][a-z0-9_]*$' "$log")"
    if printf '%s\n' "$tables" | grep -q 'stackmathgame'; then
        cat "$log"
        die "Das Datenbankschema weicht in Tabellen des Plugins von install.xml ab."
    fi
    echo "::warning::Schema: keine Abweichung im Plugin; andere Komponenten weichen ab: $(printf '%s' "$tables" | tr '\n' ' ')"
fi
[ "$(find "$plugin" -type f | wc -l)" = "$(files | wc -l)" ] || die "Dateien ausserhalb des Manifests"
(cd "$code/local" && files | sha256sum -c --strict --quiet) || die "Installierte Dateien weichen vom Manifest ab."
echo "Installierte Dateien: genau die des Manifests."

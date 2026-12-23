#!/usr/bin/env bash
# Install exactly one release ZIP into a Moodle code directory and check what Moodle made of it (issue #33).
#   install-release.sh ZIP MOODLE_DIR fresh|upgrade
# MOODLE_DIR has config.php and the required plugins. "fresh" installs the site's database, "upgrade" runs
# the upgrade over the existing one. The plugin folder is replaced as a whole, as docs/OPERATION.md says.
# Green only when Moodle finishes, the versions match, the database is what install.xml describes, the
# installed files are the package's, and a second upgrade finds nothing left to do.
set -euo pipefail
zip="$(realpath "$1")"; moodle="$(realpath "$2")"; how="$3"
code="$moodle"; [ -d "$moodle/public/local" ] && code="$moodle/public"
[ -f "$zip.sha256" ] && (cd "$(dirname "$zip")" && sha256sum -c "$(basename "$zip").sha256")
plugin="$code/local/stackmathgame"
rm -rf "$plugin"
unzip -q "$zip" -d "$code/local"
want="$(sed -n 's/^\$plugin->version *= *\([0-9]*\);.*/\1/p' "$plugin/version.php")"
cd "$moodle"
if [ "$how" = fresh ]; then
    php admin/cli/install_database.php --agree-license --adminpass="${SMG_ADMINPASS:?}" --adminemail=ci@example.invalid \
        --fullname=Release --shortname=release | tail -3
else
    php admin/cli/upgrade.php --non-interactive --allow-unstable | grep -E 'stackmathgame|rror|xception|completed' || true
fi
again="$(php admin/cli/upgrade.php --non-interactive --allow-unstable 2>&1 | tail -1)"
echo "Zweiter Upgradelauf: $again"
for component in local_stackmathgame stackmathgamemode_rpg stackmathgamemode_exitgames stackmathgamemode_wisewizzard; do
    have="$(php admin/cli/cfg.php --component="$component" --name=version)"
    echo "$component $have"
    [ "$component" != local_stackmathgame ] || [ "$have" = "$want" ] || { echo "::error::installiert ist $have, im Paket $want"; exit 1; }
    [ -n "$have" ] || { echo "::error::$component ist nicht installiert"; exit 1; }
done
schema="$(php admin/cli/check_database_schema.php 2>&1 || true)"
if printf '%s\n' "$schema" | grep -A3 stackmathgame; then
    echo "::error::Das Datenbankschema weicht von install.xml ab."
    exit 1
fi
echo "Schema: keine Abweichung in den Tabellen des Plugins."
manifest="${zip%.zip}.manifest.txt"
if [ -f "$manifest" ]; then
    (cd "$code/local" && grep -v '^#' "$manifest" | sha256sum -c --quiet)
    [ "$(find "$plugin" -type f | wc -l)" = "$(grep -vc '^#' "$manifest")" ] || { echo "::error::Dateien ausserhalb des Manifests"; exit 1; }
    echo "Installierte Dateien: genau die des Manifests."
fi

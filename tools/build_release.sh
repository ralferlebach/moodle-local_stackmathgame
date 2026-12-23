#!/usr/bin/env bash
# Build the installable release package from a commit or tree (issue #33).
#   tools/build_release.sh [TREEISH] [OUTDIR]        default: HEAD, ./dist
# git archive honours .gitattributes, so the package holds what .gitattributes lets through and nothing
# from the working directory. The same tree always gives the same ZIP (fixed time stamps). Written:
#   local_stackmathgame_<version>.zip              folder stackmathgame/, for "Install plugins"
#   local_stackmathgame_<version>.manifest.txt     SHA-256 and path of every file, the source tree
#   local_stackmathgame_<version>.zip.sha256
# The package is checked before it is written: required files there, no developer files, every file
# README and the shipped documents name present, no secrets. Exit 1 when it is not fit to ship.
set -euo pipefail
tree="${1:-HEAD}"
out="${2:-dist}"
root="$(git -C "$(dirname "$0")/.." rev-parse --show-toplevel)"
mkdir -p "$out"
out="$(cd "$out" && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
sha="$(git -C "$root" rev-parse "$tree^{tree}")"
git -C "$root" archive --format=tar --prefix=stackmathgame/ "$tree" | tar -x -C "$work"
pkg="$work/stackmathgame"
version="$(sed -n 's/^\$plugin->version *= *\([0-9]*\);.*/\1/p' "$pkg/version.php")"
[ -n "$version" ] || { echo "Keine Version in version.php." >&2; exit 1; }

fail=0
bad() { echo "NICHT AUSLIEFERBAR: $1" >&2; fail=1; }
for need in version.php lib.php db/install.xml db/upgrade.php db/services.php db/access.php lang/en/local_stackmathgame.php \
    lang/de/local_stackmathgame.php LICENSE README.md SECURITY.md docs/CHANGELOG.md docs/OPERATION.md docs/DEPENDENCIES.md \
    docs/ENTRYPOINTS.md docs/ASSET_PROVENANCE.md mode/rpg/version.php mode/exitgames/version.php mode/wisewizzard/version.php; do
    [ -f "$pkg/$need" ] || bad "$need fehlt"
done
for ban in .github .gitattributes .gitignore tools node_modules makefile phpcs.xml phpmd.xml CONTRIBUTING.md docs/sessions \
    docs/prompt-templates tests/load tests/playwright tests/jest tests/race tests/ci db/removed_files.txt; do
    [ -e "$pkg/$ban" ] && bad "$ban gehoert nicht ins Paket"
done
while read -r old; do
    [ -e "$pkg/$old" ] && bad "entfernte Datei $old ist noch da"
done < <(git -C "$root" show "$tree:db/removed_files.txt" 2>/dev/null | grep -v '^#' | grep . || true)
# Every local file a shipped document names is in the package (links to the repository are absolute).
while IFS=: read -r doc ref; do
    [ -e "$pkg/$ref" ] || bad "${doc#"$pkg"/} nennt $ref, das nicht im Paket ist"
done < <(grep -oHE '`(docs|cli)/[A-Za-z0-9_./-]+\.(md|php|json)' "$pkg/README.md" "$pkg/SECURITY.md" | sed 's/`//' | sort -u)
if grep -rIlE 'gh[pousr]_[A-Za-z0-9]{20,}|github_pat_|-----BEGIN [A-Z ]*PRIVATE KEY' "$pkg"; then
    bad "Zugangsdaten im Paket"
fi
[ "$fail" = 0 ] || exit 1

name="local_stackmathgame_$version"
(cd "$work" && find stackmathgame -exec touch -h -d '2020-01-01T00:00:00Z' {} + \
    && find stackmathgame -type f | LC_ALL=C sort > files.txt && rm -f "$out/$name.zip" \
    && TZ=UTC zip -q -X -9 "$out/$name.zip" -@ < files.txt)
{
    echo "# $name, git tree $sha, $(wc -l < "$work/files.txt") files"
    (cd "$work" && xargs -d '\n' sha256sum < files.txt)
} > "$out/$name.manifest.txt"
(cd "$out" && sha256sum "$name.zip" > "$name.zip.sha256")
echo "$out/$name.zip: $(wc -l < "$work/files.txt") Dateien, Tree $sha"
cat "$out/$name.zip.sha256"

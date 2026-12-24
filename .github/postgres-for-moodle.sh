#!/usr/bin/env bash
# Picks the PostgreSQL image for a Moodle checkout (Games-E2E dispatch), like php-for-moodle.sh for PHP.
#
#   bash .github/postgres-for-moodle.sh <moodle-dir> <moodle-branch>
#
# Prints one line "image=postgres:<major>" (append it to $GITHUB_OUTPUT).
#
# Why: a MOODLE_503_STABLE dispatch on 23.12.2026 died in the installer - Moodle 5.3 requires
# PostgreSQL 17, the workflow started 16 for every branch. The declared support matrix gets the version
# start-db.sh starts for it: 16, and 17 for Moodle 5.3. Any other branch gets what its own admin/environment.xml requires, at least
# 16; when that cannot be read the step fails instead of guessing. Whether such a run says anything
# about support: php-for-moodle.sh announces it as an additional run, not a gate.
set -euo pipefail
moodle="${1:?moodle dir}"
branch="${2:?moodle branch}"
case "$branch" in
    MOODLE_405_STABLE | MOODLE_500_STABLE | MOODLE_502_STABLE) echo "image=postgres:16"; exit 0 ;;
    MOODLE_503_STABLE) echo "image=postgres:17"; exit 0 ;;
esac
xml="$moodle/admin/environment.xml"
[ -f "$moodle/public/admin/environment.xml" ] && xml="$moodle/public/admin/environment.xml"
required=""
if [[ "$branch" =~ ^MOODLE_([0-9])([0-9][0-9])_STABLE$ ]] && [ -f "$xml" ]; then
    version="${BASH_REMATCH[1]}.$((10#${BASH_REMATCH[2]}))"
    required=$(awk -v want="<MOODLE version=\"$version\"" 'index($0, want) {on = 1} /<\/MOODLE>/ {on = 0} on' "$xml" \
        | sed -n 's/.*<VENDOR name="postgres" version="\([0-9]*\).*/\1/p' | head -n 1)
fi
if [ -z "$required" ]; then
    echo "::error::$branch is outside the declared support matrix and the PostgreSQL version it requires" \
        "could not be read from $xml." >&2
    exit 1
fi
[ "$required" -ge 16 ] || required=16
echo "image=postgres:$required"

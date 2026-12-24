#!/usr/bin/env bash
# Picks the PHP version for a Moodle checkout (Games-E2E dispatch).
#
#   bash .github/php-for-moodle.sh <moodle-dir> <moodle-branch>
#
# Prints one line "php=<x.y>" (append it to $GITHUB_OUTPUT).
#
# Why: the Games workflow installed PHP 8.2 for whatever branch was dispatched. A run on
# MOODLE_503_STABLE (22.12.2026) then died in the installer with "Moodle 5.3 or later requires at
# least PHP 8.3.0" - no test ran, and the red run looked like a product failure.
#
# Rules:
#   - The branches of the declared support matrix (4.5, 5.0, 5.2, 5.3) get the PHP the Dev CI uses for
#     them, so a Games run and a PHPUnit run of the same branch test the same PHP.
#   - Any other branch is an additional run outside that matrix. It is not refused (it may be
#     wanted on purpose), but it is announced as such, and it gets the minimum PHP that this very
#     Moodle checkout declares - read from its own phpminimumversionlib.php, not guessed here.
#   - If neither applies, it fails, instead of trying an arbitrary PHP.
set -euo pipefail

moodle="${1:?moodle dir}"
branch="${2:?moodle branch}"

case "$branch" in
    MOODLE_405_STABLE) echo "php=8.2"; exit 0 ;;
    MOODLE_500_STABLE) echo "php=8.3"; exit 0 ;;
    MOODLE_502_STABLE) echo "php=8.4"; exit 0 ;;
    MOODLE_503_STABLE) echo "php=8.3"; exit 0 ;;
esac

lib=""
for candidate in "$moodle/public/lib/phpminimumversionlib.php" "$moodle/lib/phpminimumversionlib.php"; do
    if [ -f "$candidate" ]; then
        lib="$candidate"
        break
    fi
done
if [ -z "$lib" ]; then
    echo "::error::$branch is outside the declared support matrix (4.5, 5.0, 5.2, 5.3) and its checkout" \
        "declares no minimum PHP (phpminimumversionlib.php not found)." >&2
    exit 1
fi
minimum=$(sed -n "s/.*\$minimumversion *= *'\([0-9]*\.[0-9]*\)\.[0-9]*'.*/\1/p" "$lib" | head -n 1)
if [ -z "$minimum" ]; then
    echo "::error::Could not read the minimum PHP version from $lib." >&2
    exit 1
fi
echo "::warning::$branch is not in the declared support matrix (4.5, 5.0, 5.2, 5.3). This is an" \
    "additional run on PHP $minimum, the minimum this Moodle checkout declares - not a gate." >&2
echo "php=$minimum"

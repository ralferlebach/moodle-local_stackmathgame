#!/usr/bin/env bash
# Where a Moodle checkout keeps its code, and what it needs before it can be installed.
#
#   bash .github/moodle-layout.sh <moodle-dir>
#
# Prints the folder plugins go into and the web server serves: <moodle-dir>/public since Moodle 5.1,
# <moodle-dir> before. From 5.1 on Moodle also loads libraries from vendor/, which a Git checkout does not
# have; they are installed from its own composer.lock, without development packages. Progress goes to
# stderr, so the output is the path alone.
#
# Why: the Games workflow copied every plugin to moodle/<path> and served moodle/. On 5.2 and 5.3 that is
# beside the code: the plugins would not have been part of the site (issue #33, Moodle 5.3).
set -euo pipefail
moodle="${1:?moodle dir}"
if [ ! -f "$moodle/public/version.php" ]; then
    [ -f "$moodle/version.php" ] || { echo "::error::$moodle is no Moodle checkout." >&2; exit 1; }
    echo "$moodle"
    exit 0
fi
if [ ! -f "$moodle/vendor/autoload.php" ]; then
    composer install --no-dev --no-interaction --no-progress --prefer-dist --working-dir="$moodle" >&2
fi
echo "$moodle/public"

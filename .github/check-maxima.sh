#!/usr/bin/env bash
#
# Guard for the Maxima build a browser/load workflow is about to use with STACK.
#
# Ubuntu 26.04 ships Maxima 5.49.0 built on GCL 2.7.1. That build compiles STACK's Lisp through
# gcc on every CAS call (against GCL headers the package does not ship) and, when called from
# Moodle, spins at 100% CPU instead of answering: /mod/quiz/startattempt.php never returns and every
# browser test that starts an attempt times out (reproduced locally with the same .deb; issue #18,
# L18b). STACK's own healthcheck still reports "CAS OK", so this has to be checked separately.
#
# The workflows pin a runner image whose Maxima works; this check makes a silent image change
# fail at once with a clear message instead of as six timeouts an hour later.
#
# @copyright 2026 Ralf Erlebach
# @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later

set -euo pipefail

info=$(printf 'print(build_info())$\nquit();\n' | timeout 300 maxima --very-quiet 2>&1 || true)
version=$(printf '%s\n' "$info" | sed -n 's/^Maxima[- ]version: "\(.*\)"/\1/p' | head -1)
lisp=$(printf '%s\n' "$info" | sed -n 's/^Lisp implementation version: "\(.*\)"/\1/p' | head -1)
echo "Maxima: ${version:-unbekannt}, Lisp: ${lisp:-unbekannt}"
if [ -z "$version" ]; then
    printf '%s\n' "$info" | tail -20
    echo "Maxima antwortet nicht."
    exit 1
fi
case "$lisp" in
    *"GCL 2.7"*)
        echo "Dieser Maxima-Build (GCL 2.7) haengt bei STACK-Aufrufen aus Moodle - Runner-Image pruefen."
        exit 1
        ;;
esac

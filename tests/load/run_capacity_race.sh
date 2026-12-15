#!/usr/bin/env bash
#
# Run the reward race against a fixture made by seed_capacity.php - the one entry point for CI and
# for local runs, so both pass exactly the same parameters (issue #19).
#
# Usage: tests/load/run_capacity_race.sh <seed env file> [extra k6 arguments]
#
#   php tests/load/seed_capacity.php > /tmp/cap.env
#   tests/load/run_capacity_race.sh /tmp/cap.env --summary-export=k6-capacity-summary.json
#
# Optional environment: VUS (default 30), ANSWERS (JSON, input => value; default: every part of
# the fixture's question answered right), FAULT=teardown-profile (negative check of the oracle:
# the final profile read fails after a successful setup and race, so the run must fail).
#
# The tokens are masked in GitHub Actions logs. k6's exit status is passed on unchanged.
#
# @copyright 2026 Ralf Erlebach
# @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later

set -euo pipefail

envfile="${1:?usage: run_capacity_race.sh <seed env file> [k6 args]}"
shift
get() {
    sed -n "s/^export $1='\(.*\)'$/\1/p" "$envfile"
}

for name in BASE_URL TOKEN VERIFYTOKEN QUIZID ATTEMPTID SLOT SUBMITFIELD SEQFIELD EXPECTED_XP NODES FIELDPREFIX; do
    if [ -z "$(get "$name")" ]; then
        echo "run_capacity_race.sh: $name missing in $envfile - was it written by seed_capacity.php?" >&2
        exit 2
    fi
done

if [ -n "${GITHUB_ACTIONS:-}" ]; then
    echo "::add-mask::$(get TOKEN)"
    echo "::add-mask::$(get VERIFYTOKEN)"
fi

args=(
    -e BASE_URL="$(get BASE_URL)"
    -e TOKEN="$(get TOKEN)"
    -e VERIFYTOKEN="$(get VERIFYTOKEN)"
    -e QUIZID="$(get QUIZID)"
    -e ATTEMPTID="$(get ATTEMPTID)"
    -e SLOT="$(get SLOT)"
    -e SUBMITFIELD="$(get SUBMITFIELD)"
    -e SEQFIELD="$(get SEQFIELD)"
    -e EXPECTED_XP="$(get EXPECTED_XP)"
    -e NODES="$(get NODES)"
    -e FIELDPREFIX="$(get FIELDPREFIX)"
    -e VUS="${VUS:-30}"
)
if [ -n "${ANSWERS:-}" ]; then
    args+=(-e ANSWERS="$ANSWERS")
fi
if [ -n "${FAULT:-}" ]; then
    args+=(-e FAULT="$FAULT")
fi

exec k6 run "${args[@]}" "$@" "$(dirname "$0")/stackmathgame-capacity-race.js"

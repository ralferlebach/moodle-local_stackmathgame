#!/usr/bin/env bash
# Parameters of the load workflows (re-audit 23.12.2026, issues #18/#31). Nothing a person types into
# the dispatch form and no token is ever pasted into a shell line or handed on through GITHUB_OUTPUT.
#
#   load-params.sh number NAME MIN MAX
#       Reads the variable INPUT_<NAME> from the environment and accepts a plain whole number within
#       MIN..MAX only; then writes NAME=<number> to $GITHUB_ENV. Anything else ends the job.
#   load-params.sh target SEEDFILE OUTFILE
#       Takes the values a seed script printed (export KEY='value'), masks the token in the job log
#       before anything else happens, checks every value and writes a file only its owner can read:
#       OUTFILE as shell assignments for k6, OUTFILE.properties for JMeter.
#   load-params.sh local-url URL
#       Only the throw-away site of this very job is a load target (loopback address).
#
# Rejected values are not repeated in the log.
set -euo pipefail

reject() { echo "::error::load-params: $1" >&2; exit 2; }

local_url() {
    [[ "$1" =~ ^http://(127\.0\.0\.1|localhost)(:[0-9]{1,5})?$ ]] \
        || reject "das Lastziel ist nicht die eigene Wegwerf-Site dieses Jobs"
}

case "${1:-}" in
    number)
        name="$2"; min="$3"; max="$4"
        var="INPUT_$name"
        value="${!var-}"
        [[ "$value" =~ ^[1-9][0-9]{0,5}$ ]] || reject "$name ist keine positive ganze Zahl"
        { [ "$value" -ge "$min" ] && [ "$value" -le "$max" ]; } || reject "$name liegt nicht in $min..$max"
        echo "$name=$value" >> "${GITHUB_ENV:?}"
        echo "$name=$value"
        ;;
    target)
        seed="$2"; out="$3"
        get() { sed -n "s/^export $1='\(.*\)'$/\1/p" "$seed"; }
        token="$(get TOKEN)"
        [ -n "$token" ] && echo "::add-mask::$token"
        pass="$(get SMG_LOAD_PASS)"
        [ -n "$pass" ] && echo "::add-mask::$pass"
        [[ "$token" =~ ^[A-Za-z0-9]{32,128}$ ]] || reject "die Seed-Datei enthaelt kein gueltiges Token"
        base="$(get BASE_URL)"
        local_url "$base"
        umask 077
        : > "$out"; : > "$out.properties"
        chmod 600 "$out" "$out.properties"
        printf "BASE_URL='%s'\nTOKEN='%s'\n" "$base" "$token" >> "$out"
        printf 'base_url=%s\ntoken=%s\n' "$base" "$token" >> "$out.properties"
        for key in COURSEID CMID QUIZID; do
            value="$(get "$key")"
            [[ "$value" =~ ^[1-9][0-9]*$ ]] || reject "$key fehlt in der Seed-Datei oder ist keine Zahl"
            printf "%s='%s'\n" "$key" "$value" >> "$out"
            printf '%s=%s\n' "${key,,}" "$value" >> "$out.properties"
        done
        echo "Lastziel uebernommen: $base"
        ;;
    local-url)
        local_url "${2:-}"
        ;;
    *)
        reject "Aufruf: number NAME MIN MAX | target SEEDFILE OUTFILE | local-url URL"
        ;;
esac

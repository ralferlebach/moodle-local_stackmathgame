#!/usr/bin/env bash
# Shallow clone of a PUBLIC repository with a bounded retry for transient failures (issue #18, L18b).
#
#   bash .github/git-clone-retry.sh <url> <branch> <dest> [<fallback-branch>]
#
# Why: a Collaboration run died in "Check out Moodle" with HTTP 403 and exit 128 before any browser
# test ran. An unauthenticated clone from github.com that is refused with 403/429 or cut off with 5xx,
# a reset or an early EOF is an infrastructure fault (rate limit, abuse detection, outage), not a fact
# about the code under test. It is retried at most three times with growing pauses; everything else
# (unknown branch, unknown repository, local disk errors) fails at once, because waiting cannot fix it.
#
# What it never does:
#   - add credentials: the URL stays the anonymous https URL, no token is read or printed;
#   - switch branches silently: a fallback branch is used only when one is passed AND the requested
#     branch does not exist, and that is printed as a warning;
#   - retry a test: only the clone is repeated.
#
# On success it prints "<url> <branch> <sha>" so the tested state is part of the log.
set -uo pipefail
export GIT_TERMINAL_PROMPT=0

url="${1:?url}"
branch="${2:?branch}"
dest="${3:?dest}"
fallback="${4:-}"

attempts=3
pause=10
log="$(mktemp)"
trap 'rm -f "$log"' EXIT

classify () {
  # Prints "transient", "nobranch" or "fatal" for the stderr of a failed clone.
  if grep -qiE "Remote branch .* not found|couldn't find remote ref" "$log"; then
    echo nobranch
  elif grep -qiE "returned error: (403|429|5[0-9][0-9])|HTTP (403|429|5[0-9][0-9])|Could not resolve host|Connection (reset|timed out|refused)|early EOF|RPC failed|unexpected disconnect|gnutls_handshake|SSL_ERROR|Operation timed out" "$log"; then
    echo transient
  else
    echo fatal
  fi
}

try_clone () {
  local ref="$1" i kind
  for i in $(seq 1 "$attempts"); do
    rm -rf "$dest"
    if git clone --quiet --depth 1 --branch "$ref" "$url" "$dest" 2> "$log"; then
      echo "$url $ref $(git -C "$dest" rev-parse HEAD)"
      return 0
    fi
    kind=$(classify)
    echo "::warning::git clone $url ($ref) Versuch $i/$attempts fehlgeschlagen ($kind):" >&2
    sed 's/^/    /' "$log" >&2
    case "$kind" in
      nobranch) return 2 ;;
      fatal) return 1 ;;
    esac
    if [ "$i" -lt "$attempts" ]; then
      echo "    transienter Fehler, neuer Versuch in ${pause}s" >&2
      sleep "$pause"
      pause=$((pause * 3))
    fi
  done
  echo "::error::git clone $url ($ref) nach $attempts Versuchen weiterhin abgewiesen - Infrastrukturfehler, kein Testergebnis." >&2
  return 1
}

try_clone "$branch"
rc=$?
if [ "$rc" -eq 2 ] && [ -n "$fallback" ] && [ "$fallback" != "$branch" ]; then
  echo "::warning::Branch '$branch' existiert in $url nicht - verwende ausdruecklich den Standardbranch '$fallback'." >&2
  try_clone "$fallback"
  rc=$?
fi
exit "$rc"

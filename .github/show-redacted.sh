#!/usr/bin/env bash
# Show a log in the public job log, only through the artefact redaction (issues #5, #18).
#   show-redacted.sh [-n LINES] FILE [FILE ...]
# Each file (or its last LINES lines) is copied, the copy redacted with redact_artifacts.py (session
# cookies, sesskeys, tokens, passwords, the job's GITHUB_TOKEN) and shown only when the redactor
# succeeded and its scan is clean. Fail closed: a redactor that fails, cannot run or leaves anything
# behind shows nothing of that file - not even a tail - and the exit code is 1.
set -u
lines=''
if [ "${1:-}" = "-n" ]; then
    lines="${2:-}"
    shift 2
fi
here="$(cd "$(dirname "$0")" && pwd)"
work="$(mktemp -d)" || exit 1
trap 'rm -rf "$work"' EXIT
rc=0
for src in "$@"; do
    if [ ! -e "$src" ]; then
        echo "==> $src: nicht vorhanden."
        continue
    fi
    copy="$work/$(basename "$src")"
    if [ -n "$lines" ]; then
        tail -n "$lines" "$src" > "$copy" || { echo "==> $src: nicht lesbar."; rc=1; continue; }
    else
        cat "$src" > "$copy" || { echo "==> $src: nicht lesbar."; rc=1; continue; }
    fi
    if python3 -I "$here/redact_artifacts.py" --secret-env GITHUB_TOKEN "$copy" > "$work/redact.out" 2>&1; then
        echo "==> $src (redigiert${lines:+, letzte $lines Zeilen}):"
        cat "$copy"
    else
        # Only the redactor's own verdict, which names rules and files, never values.
        echo "==> $src: Redaktion fehlgeschlagen - der Inhalt wird nicht angezeigt."
        grep -E '^(Abbruch|::error::Nicht redigiert)' "$work/redact.out" | head -5
        rc=1
    fi
    rm -f "$copy"
done
exit $rc

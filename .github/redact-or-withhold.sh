#!/usr/bin/env bash
# Redact artefacts before they are uploaded, or withhold them (issue #18).
#   redact-or-withhold.sh PATH [PATH ...]
# Every existing path (file or directory) is redacted in place with redact_artifacts.py (session
# cookies, sesskeys, tokens, passwords, Authorization and Cookie headers, the job's GITHUB_TOKEN).
# Fail closed: when the redactor fails, cannot run or its scan finds anything left, the paths are
# deleted, so the upload that follows has nothing to publish, and the exit code is 1. Missing paths
# are skipped; none at all is not an error.
set -u
here="$(cd "$(dirname "$0")" && pwd)"
paths=()
for p in "$@"; do
    [ -e "$p" ] && paths+=("$p")
done
if [ "${#paths[@]}" -eq 0 ]; then
    echo "Nothing to redact."
    exit 0
fi
out="$(mktemp)"
trap 'rm -f "$out"' EXIT
if python3 -I "$here/redact_artifacts.py" --secret-env GITHUB_TOKEN "${paths[@]}" > "$out" 2>&1; then
    tail -n 3 "$out"
    exit 0
fi
# Only the redactor's own verdict, which names rules and files, never values.
grep -E '^(Abbruch|::error::Nicht redigiert)' "$out" | head -10
echo "::error::Redaktion fehlgeschlagen - die Artefakte werden zurückgehalten (gelöscht): ${paths[*]}"
rm -rf "${paths[@]}"
exit 1

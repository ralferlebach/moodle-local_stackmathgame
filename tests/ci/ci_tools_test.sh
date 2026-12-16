#!/usr/bin/env bash
# Self-test of the two CI helpers that decide what a workflow run means (issue #18):
#   .github/git-clone-retry.sh   bounded retry for transient refusals, explicit fallback, no retry on fatal
#   .github/redact_artifacts.py  removes session data from artefacts, refuses an unclean upload
# Runs offline: git is replaced by a stub and the repository is a local bare repository.
#   bash tests/ci/ci_tools_test.sh
set -u
here="$(cd "$(dirname "$0")/../.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
fail=0
check () { if [ "$1" = "$2" ]; then echo "ok   - $3"; else echo "FAIL - $3 (erwartet $2, war $1)"; fail=1; fi; }

# A local repository with branch main stands in for github.com.
git init -q --bare "$work/repo.git"
git clone -q "$work/repo.git" "$work/seed" 2>/dev/null
git -C "$work/seed" -c user.name=t -c user.email=t@t commit -q --allow-empty -m init
git -C "$work/seed" push -q origin HEAD:main 2>/dev/null
url="file://$work/repo.git"
retry="$work/retry.sh"
sed 's/^pause=10$/pause=0/' "$here/.github/git-clone-retry.sh" > "$retry"

# Stub: the first $FAILS clones are refused with the given message, then the real git runs.
mkdir -p "$work/bin"
cat > "$work/bin/git" <<STUB
#!/bin/bash
n=\$(cat "$work/count" 2>/dev/null || echo 0)
if [ "\$1" = clone ] && [ "\$n" -lt "\${FAILS:-0}" ]; then
  echo \$((n + 1)) > "$work/count"; echo "\$MSG" >&2; exit 128
fi
exec $(command -v git) "\$@"
STUB
chmod +x "$work/bin/git"

run () { rm -f "$work/count"; rm -rf "$work/dest"; PATH="$work/bin:$PATH" bash "$retry" "$@" > "$work/out" 2> "$work/err"; echo $?; }
check "$(FAILS=2 MSG='error: RPC failed; HTTP 403 curl 22 The requested URL returned error: 403' run "$url" main "$work/dest")" 0 "zwei transiente 403 werden wiederholt, dritter Versuch klont"
check "$(cat "$work/count")" 2 "genau zwei abgewiesene Versuche"
grep -q " main [0-9a-f]\{40\}$" "$work/out"; check $? 0 "SHA wird ausgegeben"
check "$(FAILS=5 MSG='error: The requested URL returned error: 403' run "$url" main "$work/dest")" 1 "dauerhafte 403 nach drei Versuchen rot"
check "$(cat "$work/count")" 3 "hoechstens drei Versuche"
check "$(FAILS=5 MSG='fatal: repository not found' run "$url" main "$work/dest")" 1 "fataler Fehler sofort rot"
check "$(cat "$work/count")" 1 "fataler Fehler ohne Wiederholung"
check "$(run "$url" develop "$work/dest")" 2 "fehlender Branch ohne Fallback rot"
check "$(run "$url" develop "$work/dest" main)" 0 "fehlender Branch mit ausdruecklichem Fallback"
grep -q "verwende ausdruecklich den Standardbranch 'main'" "$work/err"; check $? 0 "Fallback wird angekuendigt"

# Redaction: planted secrets in a text file, a zip entry (trace resource) and a gz log.
red="$here/.github/redact_artifacts.py"
mkdir -p "$work/art"
printf 'GET /lib/ajax/service.php?sesskey=AbCdEf1234&info=x\nCookie: MoodleSessionci=0123456789abcdef\n' > "$work/art/server.log"
gzip -c "$work/art/server.log" > "$work/art/server.log.gz"
python3 - "$work/art/trace.zip" <<'PY'
import sys, zipfile
with zipfile.ZipFile(sys.argv[1], 'w') as z:
    z.writestr('trace.network', '{"name":"MoodleSessionci","value":"s3cr3t"} {"name":"Authorization","value":"Bearer x"}')
    z.writestr('resources/a.dat', 'logintoken=AAAABBBBCCCC&username=u&password=Admin!23')
    z.writestr('resources/b.dat', 'wstoken=0123456789abcdef0123456789abcdef')
PY
python3 -I "$red" --scan-only "$work/art" > /dev/null; check $? 1 "Scan erkennt ungeschuetzte Daten"
python3 -I "$red" "$work/art" > "$work/red"; check $? 0 "Redaktion und Nachscan sauber"
python3 -I - "$work/art/trace.zip" <<'PY'
import sys, zipfile
z = zipfile.ZipFile(sys.argv[1]); s = b''.join(z.read(n) for n in z.namelist())
sys.exit(0 if all(x not in s for x in [b's3cr3t', b'Admin!23', b'AAAABBBBCCCC', b'Bearer x', b'0123456789abcdef0123']) else 1)
PY
check $? 0 "Trace-Eintraege ohne Cookie, Passwort, Token"
gzip -dc "$work/art/server.log.gz" | grep -q "AbCdEf1234\|0123456789abcdef"; check $? 1 "gz-Log redigiert"
printf 'leak ghp_%s\n' "$(printf 'x%.0s' $(seq 1 30))" > "$work/art/leak.txt"
python3 -I "$red" --scan-only "$work/art" > /dev/null; check $? 1 "GitHub-Token-Muster wird erkannt"
python3 -I "$red" "$work/art" > /dev/null; check $? 0 "GitHub-Token-Muster wird entfernt"
echo "job token value-1234" > "$work/art/leak.txt"
LEAK='value-1234' python3 -I "$red" --scan-only --secret-env LEAK "$work/art" > /dev/null; check $? 1 "Wert eines Job-Geheimnisses wird erkannt"
rm "$work/art/leak.txt"
LEAK='value-1234' python3 -I "$red" --scan-only --secret-env LEAK "$work/art" > /dev/null; check $? 0 "ohne Geheimnis sauber"
exit $fail

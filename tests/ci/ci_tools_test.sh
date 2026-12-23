#!/usr/bin/env bash
# Self-test of the CI helpers that decide what a workflow run means (issue #18):
#   .github/git-clone-retry.sh   bounded retry for transient refusals, explicit fallback, no retry on fatal
#   .github/redact_artifacts.py  removes session data from artefacts, refuses an unclean upload
#   .github/start-db.sh          database from the first registry that serves it, ready before use
#   .github/show-redacted.sh     a log in the public job log only redacted, nothing when redaction fails
#   .github/redact-or-withhold.sh  artefacts redacted before upload, deleted when redaction fails
#   .github/php-for-moodle.sh    Games-E2E PHP: declared matrix as in Dev CI, other branches their own minimum
# Runs offline: git and docker are replaced by stubs, the repository is a local bare repository.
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
# Database start: docker is a stub. Registries listed in $REFUSE answer like Docker Hub did on
# 16.12.2026; the database answers after $READY_AFTER readiness probes.
cat > "$work/bin/docker" <<'STUB'
#!/bin/bash
log="$STUBDIR/docker.log"; echo "$*" >> "$log"
case "$1" in
  pull) for r in $REFUSE; do case "$2" in "$r"/*) echo "Error response from daemon: unauthorized: incorrect username or password" >&2; exit 1;; esac; done; exit 0 ;;
  image) ref="${!#}"; echo "${ref%:*}@sha256:0000"; exit 0 ;;
  run|rm|logs) exit 0 ;;
  exec) n=$(cat "$STUBDIR/probes" 2>/dev/null || echo 0); echo $((n + 1)) > "$STUBDIR/probes"; [ "$n" -ge "${READY_AFTER:-0}" ]; exit $? ;;
esac
exit 0
STUB
chmod +x "$work/bin/docker"
db () { rm -f "$work/docker.log" "$work/probes"; STUBDIR="$work" PATH="$work/bin:$PATH" SMG_DB_PAUSE=0 SMG_DB_WAIT=4 \
  SMG_DB_REGISTRIES="one.example/library two.example/library hub.example/library" bash "$here/.github/start-db.sh" "$@" > "$work/dbout" 2>&1; echo $?; }
check "$(REFUSE='one.example/library' db postgres)" 0 "erste Registry verweigert, zweite liefert"
check "$(grep -c '^pull one.example' "$work/docker.log")" 2 "verweigernde Registry genau zweimal versucht"
grep -q "^using two.example/library/postgres:16 (two.example/library/postgres@sha256:0000)" "$work/dbout"; check $? 0 "verwendetes Image steht mit Digest seiner Registry im Log"
grep -q -- "-e POSTGRES_HOST_AUTH_METHOD=trust two.example/library/postgres:16" "$work/docker.log"; check $? 0 "PostgreSQL wie der Service-Container (trust)"
check "$(REFUSE='one.example/library two.example/library hub.example/library' db mariadb)" 1 "keine Registry liefert: rot"
grep -q "No registry served mariadb:10.11" "$work/dbout"; check $? 0 "rot mit Benennung des Images"
check "$(grep -c '^run' "$work/docker.log")" 0 "ohne Image wird nichts gestartet"
check "$(READY_AFTER=1 db mariadb)" 0 "wartet, bis die Datenbank antwortet"
check "$(cat "$work/probes")" 2 "genau so lange wie noetig"
check "$(READY_AFTER=99 db postgres)" 1 "antwortet nie: rot nach dem Limit"
check "$(SMG_DB_USER=moodle SMG_DB_PASSWORD=moodle SMG_DB_NAME=moodle db postgres)" 0 "eigener Login (Browser-Workflows)"
grep -q -- "-e POSTGRES_USER=moodle -e POSTGRES_PASSWORD=moodle -e POSTGRES_DB=moodle" "$work/docker.log"; check $? 0 "Login und Datenbank uebergeben"
check "$(db postgres postgres@sha256:6efd)" 0 "Digest-gepinntes Image"
grep -q "^pull one.example/library/postgres@sha256:6efd" "$work/docker.log"; check $? 0 "Digest bleibt erhalten"
check "$(db oracle)" 2 "unbekannte Datenbank: Aufruf falsch"
# Logs in the job log (issue #18): only redacted, and nothing at all when the redaction fails.
show="$here/.github/show-redacted.sh"
mkdir -p "$work/logs"
{
  echo "[200]: GET /my/ first line"
  echo "[200]: POST /lib/ajax/service.php?sesskey=MARKSESSKEY123 Cookie: MoodleSessionci=MARKCOOKIE987"
  echo "[303]: POST /login/index.php username=s&password=MARKPASSWORD42&logintoken=MARKLOGINTOKEN555"
  echo "[200]: GET /my/ last line"
} > "$work/logs/server.log"
cp "$work/logs/server.log" "$work/logs/original.log"
out="$(GITHUB_TOKEN='' bash "$show" -n 3 "$work/logs/server.log" 2>&1)"; rc=$?
check "$rc" 0 "redigiertes Log wird gezeigt"
printf '%s' "$out" | grep -q "last line"; check $? 0 "die letzten Zeilen erscheinen"
printf '%s' "$out" | grep -q "first line"; check $? 1 "nur die verlangten letzten Zeilen"
printf '%s' "$out" | grep -qE "MARK(SESSKEY|COOKIE|PASSWORD|LOGINTOKEN)"; check $? 1 "keine Sitzungsdaten im gezeigten Log"
cmp -s "$work/logs/server.log" "$work/logs/original.log"; check $? 0 "das Log selbst bleibt unveraendert"
# A secret the rules cannot know (the job token's value) is found by the scan: nothing is shown.
echo "[200]: GET /x?leak=MARKJOBTOKEN0815 last line" >> "$work/logs/server.log"
out="$(GITHUB_TOKEN='MARKJOBTOKEN0815' bash "$show" -n 3 "$work/logs/server.log" 2>&1)"; rc=$?
check "$rc" 1 "Fund nach der Redaktion: rot"
printf '%s' "$out" | grep -q "MARKJOBTOKEN0815"; check $? 1 "der Fund wird nicht gezeigt"
printf '%s' "$out" | grep -q "last line"; check $? 1 "und auch sonst nichts aus dem Log"
printf '%s' "$out" | grep -q "Redaktion fehlgeschlagen"; check $? 0 "das Scheitern wird benannt"
# A redactor that breaks (crash, missing python module ...) shows nothing either.
mkdir -p "$work/broken"
cp "$show" "$work/broken/show-redacted.sh"
printf 'raise SystemExit(3)\n' > "$work/broken/redact_artifacts.py"
out="$(bash "$work/broken/show-redacted.sh" -n 3 "$work/logs/original.log" 2>&1)"; rc=$?
check "$rc" 1 "kaputter Redaktor: rot"
printf '%s' "$out" | grep -qE "MARK|line"; check $? 1 "kaputter Redaktor: nichts aus dem Log"
# The workflows show server logs only this way: no raw tail/cat of a server or web log.
raw="$(grep -nE '(tail|cat)[^|]*(moodle-server|behat-web|server-tail|unanswered)\.log' "$here"/.github/workflows/*.yml "$here"/.github/*.sh | grep -v show-redacted || true)"
check "$raw" "" "kein ungefiltertes Serverlog in Workflows und Helfern"
raw="$(grep -nE 'redact_artifacts\.py[^\n]*\|\| *true' "$here"/.github/workflows/*.yml || true)"
check "$raw" "" "keine Redaktion mit '|| true'"
# Re-audit 21.12. (#18): header names in any case, name/value objects in any field order, headers as
# JSON keys - and a credential in a form no rule rewrites withholds the artefact. Fake values only.
{
  echo "authorization: Bearer SYNTHETIC_ABC_1234567890"
  echo "Proxy-Authorization: Basic U1lOVEhFVElDOnNlY3JldA=="
  echo '{"value":"SYNTHETIC_COOKIE_ABC","name":"MoodleSession"}'
  echo '"headers":[{"value":"Bearer SYNTHETICHDRVALUE99","name":"AUTHORIZATION"}]'
  echo '{\"value\":\"SYNTHETIC_ESCAPED_COOKIE\",\"name\":\"MoodleSession\"}'
  echo '{"Authorization":"Bearer SYNTHETICJSONHDR1234","cookie":"a=SYNTHETICJSONCOOKIE"}'
  echo "set-cookie: MoodleSession=SYNTHETICSETCOOKIE; path=/"
  echo "kept line"
} > "$work/logs/cases.log"
out="$(GITHUB_TOKEN='' bash "$show" "$work/logs/cases.log" 2>&1)"; rc=$?
check "$rc" 0 "Groß-/Kleinschreibung und Feldreihenfolge: redigiert gezeigt"
printf '%s' "$out" | grep -q "SYNTHETIC"; check $? 1 "keine der Fake-Zugangsdaten sichtbar"
printf '%s' "$out" | grep -q "kept line"; check $? 0 "der Rest des Logs bleibt lesbar"
# An unknown format: a bearer token outside any header the rules know - withheld, not shown.
echo "trace: token was bearer SYNTHETICUNKNOWNFORMAT123 in a free-text field" > "$work/logs/unknown.log"
out="$(GITHUB_TOKEN='' bash "$show" "$work/logs/unknown.log" 2>&1)"; rc=$?
check "$rc" 1 "unbekanntes Format: rot"
printf '%s' "$out" | grep -q "SYNTHETICUNKNOWNFORMAT123"; check $? 1 "unbekanntes Format: nichts gezeigt"
# Artefacts before upload: redacted in place, or withheld (deleted) when anything is left.
withhold="$here/.github/redact-or-withhold.sh"
mkdir -p "$work/art/ok" "$work/art/bad"
cp "$work/logs/cases.log" "$work/art/ok/"
GITHUB_TOKEN='' bash "$withhold" "$work/art/ok" "$work/art/missing" > /dev/null 2>&1; rc=$?
check "$rc" 0 "Artefakt redigiert, fehlender Pfad übergangen"
grep -q "SYNTHETIC" "$work/art/ok/cases.log"; check $? 1 "Artefakt ohne Fake-Zugangsdaten"
cp "$work/logs/unknown.log" "$work/art/bad/"
GITHUB_TOKEN='' bash "$withhold" "$work/art/bad" > /dev/null 2>&1; rc=$?
check "$rc" 1 "nicht redigierbares Artefakt: rot"
[ -e "$work/art/bad" ]; check $? 1 "nicht redigierbares Artefakt zurückgehalten (gelöscht)"
# Every upload of every workflow waits for a redaction step's success.
ungated="$(python3 - "$here"/.github/workflows/*.yml <<'PY'
import re, sys
bad = []
for f in sys.argv[1:]:
    lines = open(f).read().split('\n')
    for i, line in enumerate(lines):
        if 'actions/upload-artifact' in line:
            cond = ' '.join(l for l in lines[max(0, i - 2):i] if l.strip().startswith('if:'))
            if 'steps.redact' not in cond and 'success()' not in cond:
                bad.append(f'{f.split("/")[-1]}:{i + 1}')
print(' '.join(bad))
PY
)"
check "$ungated" "" "jeder Upload wartet auf eine erfolgreiche Redaktion"

# Text a test writes to a public place, and a run's output on its way to the job log (issue #18).
printf 'GET /a.php?sesskey=SYNTHETIC1234567&x=1\nplain\nBearer SYNTHETICUNKNOWN1234567890\n' > "$work/stream.in"
python3 -I "$red" --stream < "$work/stream.in" > "$work/stream.out"; rc=$?
check "$rc" 0 "Stream-Filter: Exit 0, das Urteil bleibt beim Kommando"
grep -q "SYNTHETIC" "$work/stream.out"; check $? 1 "Stream-Filter: kein Fake-Wert im Joblog"
grep -q "^plain$" "$work/stream.out"; check $? 0 "Stream-Filter: harmlose Zeilen bleiben lesbar"
grep -q "Zeile zurueckgehalten: suspect:bearer" "$work/stream.out"; check $? 0 "Stream-Filter: unbekanntes Format zeilenweise zurueckgehalten"
printf 'x?sesskey=SYNTHETIC1234567' | python3 -I "$red" --text > "$work/text.out"; rc=$?
check "$rc" 0 "Text-Filter: redigierbarer Text wird gezeigt"
grep -q "SYNTHETIC" "$work/text.out"; check $? 1 "Text-Filter: ohne Fake-Wert"
printf 'Basic U1lOVEhFVElDVU5LTk9XTkZPUk1BVA==' | python3 -I "$red" --text > "$work/text.out" 2>/dev/null; rc=$?
check "$rc" 1 "Text-Filter: unbekanntes Format rot"
[ -s "$work/text.out" ]; check $? 1 "Text-Filter: unbekanntes Format nichts gezeigt"
# Every Playwright run's output reaches the job log only through the stream filter.
unfiltered="$(grep -nE 'npm (test|run e2e)' "$here"/.github/workflows/*.yml | grep -v -- '--stream' | sed 's/:.*//' | sort -u | tr '\n' ' ')"
check "$unfiltered" "" "jede Playwright-Ausgabe läuft durch den Stream-Filter"

# PHP for a Games-E2E dispatch: the declared matrix like the Dev CI, any other branch the minimum
# its own checkout declares (announced, not a gate), and no guess when there is nothing to read.
phpfor="$here/.github/php-for-moodle.sh"
check "$(bash "$phpfor" "$work/none" MOODLE_405_STABLE 2>/dev/null)" "php=8.2" "Games-PHP 4.5 wie Dev-CI"
check "$(bash "$phpfor" "$work/none" MOODLE_502_STABLE 2>/dev/null)" "php=8.4" "Games-PHP 5.2 wie Dev-CI"
mkdir -p "$work/m53/public/lib"
printf "<?php\nfunction f() {\n    \$minimumversion = '8.3.0';\n}\n" > "$work/m53/public/lib/phpminimumversionlib.php"
check "$(bash "$phpfor" "$work/m53" MOODLE_503_STABLE 2>"$work/err")" "php=8.3" "Games-PHP 5.3 aus der Moodle-eigenen Mindestversion"
grep -q "not in the declared support matrix" "$work/err"; check $? 0 "5.3 als Zusatzlauf ausserhalb der Matrix angekuendigt"
bash "$phpfor" "$work/none" MOODLE_503_STABLE > /dev/null 2>&1; check $? 1 "ohne lesbare Mindestversion rot statt geraten"
# Jest runs even when the audit fails, and both decide the step.
for wf in moodle-plugin-ci-dev.yml moodle-plugin-ci-main.yml; do
  grep -q 'npm audit --audit-level=high 2>&1 | tee ../../../ci-logs/jest-audit.log || auditstatus=1' "$here/.github/workflows/$wf"
  check $? 0 "$wf: Audit stoppt Jest nicht"
  grep -q '\[ "\$auditstatus" = 0 \] && \[ "\$jeststatus" = 0 \]' "$here/.github/workflows/$wf"
  check $? 0 "$wf: Audit und Jest entscheiden gemeinsam"
done

exit $fail

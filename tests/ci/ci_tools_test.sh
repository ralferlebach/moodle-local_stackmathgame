#!/usr/bin/env bash
# Self-test of the CI helpers that decide what a workflow run means (issue #18):
#   .github/git-clone-retry.sh   bounded retry for transient refusals, explicit fallback, no retry on fatal
#   .github/redact_artifacts.py  removes session data from artefacts, refuses an unclean upload
#   .github/start-db.sh          database from the first registry that serves it, ready before use
#   .github/show-redacted.sh     a log in the public job log only redacted, nothing when redaction fails
#   .github/redact-or-withhold.sh  artefacts redacted before upload, deleted when redaction fails
#   .github/load-params.sh       load workflows: inputs as whole numbers within limits, token masked first
#   .github/workflows            minimal permissions, actions pinned to a commit, no pasted-in inputs
#   tools/coverage_gate.php, tools/sbom.py, tools/build_release.sh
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
check "$(MOODLE_BRANCH=MOODLE_503_STABLE db postgres)" 0 "Moodle 5.3 auf PostgreSQL"
grep -q "^run .*/postgres:17$" "$work/docker.log"; check $? 0 "  startet PostgreSQL 17"
check "$(MOODLE_BRANCH=MOODLE_503_STABLE db mariadb)" 0 "Moodle 5.3 auf MariaDB"
grep -q "^run .*/mariadb:11.4$" "$work/docker.log"; check $? 0 "  startet MariaDB 11.4"
check "$(MOODLE_BRANCH=MOODLE_502_STABLE db mariadb)" 0 "Moodle 5.2 auf MariaDB"
grep -q "^run .*/mariadb:10.11$" "$work/docker.log"; check $? 0 "  bleibt bei MariaDB 10.11"
# Where the code is, and Composer only where Moodle needs it.
mkdir -p "$work/l45" "$work/l53/public"; touch "$work/l45/version.php" "$work/l53/public/version.php"
printf '#!/bin/bash\necho "$*" >> "$STUBDIR/composer.log"\n' > "$work/bin/composer"; chmod +x "$work/bin/composer"
layout () { STUBDIR="$work" PATH="$work/bin:$PATH" bash "$here/.github/moodle-layout.sh" "$1" 2>/dev/null; }
check "$(layout "$work/l45")" "$work/l45" "Layout 4.5: Code im Moodle-Ordner"
[ -e "$work/composer.log" ]; check $? 1 "  ohne Composer"
check "$(layout "$work/l53")" "$work/l53/public" "Layout 5.3: Code in public/"
check "$(grep -c -- '--no-dev' "$work/composer.log")" 1 "  Bibliotheken aus Moodles composer.lock"
layout "$work/none" > /dev/null; check $? 1 "Layout: kein Moodle, rot"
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

# Re-audit 23.12. (#18): a credential need not sit in one line. Fake values only; every one of them
# starts with SYNTH, and the pieces of the ones a line break cuts end in CUTPART.
cat > "$work/multi.in" <<'MULTI'
before the objects
{
  "name": "sesskey",
  "value": "SYNTHOBJECT0001"
}
{ name: 'MoodleSession',
  value: 'SYNTHNODEPRINT0002' }
[
  {
    "value": "SYNTHREVERSED0003",
    "domain": "127.0.0.1",
    "name": "Authorization"
  }
]
Authorization:
  Bearer SYNTHHEADER0004abcdefgh
cookie:
 SYNTHCOOKIE0005CUTPART
GET /lib/ajax/service.php?sesskey=
SYNTHURL0006&info=x
GET /lib/ajax/service.php?sesskey=SYNT
HURLCUTPART done
"wstoken": "SYNTHWSTOKEN
0008CUTPART"
opts { password: 'SYNTHPASSWORD0009' }
{\"name\":\"cookie\",
\"value\":\"SYNTHESCAPED0010\"}
after the objects
MULTI
python3 -I "$red" --stream < "$work/multi.in" > "$work/multi.out"; rc=$?
check "$rc" 0 "Stream-Filter mehrzeilig: Exit 0"
grep -qE "SYNT|CUTPART" "$work/multi.out"; check $? 1 "Stream-Filter mehrzeilig: Objekte, Header und geteilte Werte ohne Fake-Wert"
check "$(grep -cE '^(before|after) the objects$' "$work/multi.out")" 2 "Stream-Filter mehrzeilig: der Rest bleibt lesbar"
# The same output in small pieces, as a pipe delivers it: the result is the same.
python3 -c "
import sys, time
data = open(sys.argv[1]).read()
for i in range(0, len(data), 7):
    sys.stdout.write(data[i:i + 7]); sys.stdout.flush()
" "$work/multi.in" | python3 -I "$red" --stream > "$work/chunk.out"
cmp -s "$work/multi.out" "$work/chunk.out"; check $? 0 "Stream-Filter: Chunk-Grenzen aendern nichts"
# An object that never ends (the run was killed): its sensitive key withholds the rest.
printf 'ok line\n{ "name": "sesskey",\n  "extra": "SYNTHUNFINISHED0011",\n' | python3 -I "$red" --stream > "$work/open.out"
grep -q "SYNTH" "$work/open.out"; check $? 1 "Stream-Filter: abgebrochenes Objekt nicht gezeigt"
grep -q "^ok line$" "$work/open.out"; check $? 0 "Stream-Filter: was davor stand, bleibt"
# An object longer than the filter holds back: the value behind the limit does not slip through.
{ echo '{ "name": "sesskey",'; for i in $(seq 1 260); do echo "  \"k$i\": $i,"; done; echo '  "value": "SYNTHBEHINDLIMIT0012" }'; echo "later line"; } \
  | python3 -I "$red" --stream > "$work/long.out"
grep -q "SYNTH" "$work/long.out"; check $? 1 "Stream-Filter: Wert hinter der Haltegrenze nicht gezeigt"
grep -q "^later line$" "$work/long.out"; check $? 0 "Stream-Filter: danach geht es normal weiter"
# Re-audit 2026122300 (#18): objects are read, not matched - what is nested in one, and braces, quotes or
# escapes in its value, change nothing. Each case goes through all three public ways: text, stream, file.
python3 -I - "$work/shapes" <<'PY'
import json, os, sys
v = 'SYNTH{SHAPE}0014'
pair = lambda name, **more: dict(name=name, **more, value=v)
shapes = {
    'nested-then-value': json.dumps(pair('sesskey', metadata={'a': {'b': 1}})),
    'nested-object-named': json.dumps({'name': 'x', 'metadata': {'name': 'sesskey'}, 'value': v}),
    'braces-in-value': json.dumps(pair('password')),
    'unbalanced-brace-in-value': json.dumps({'value': '}' + v + '{"', 'type': 'x', 'name': 'password'}),
    'printed-over-lines': json.dumps(pair('MoodleSession', metadata={'note': '}'}), indent=2),
    'escaped-once': json.dumps({'body': json.dumps(pair('cookie', m={'n': [1]}))}),
    'escaped-twice': json.dumps({'a': json.dumps({'b': json.dumps(pair('token', m={}))})}),
    'node-print': "{ name: 'sesskey', meta: { a: [ 1, 2 ] }, value: '%s' }" % v,
    'entries': json.dumps([['sesskey', v], ['info', 'x']]),
    'map-print': "Map(1) { 'password' => '%s' }" % v,
    'credential-as-object': json.dumps({'password': {'value': v}}),
    'html-field': '<input type="hidden" value="%s" name="sesskey">' % v,
    'html-in-json': json.dumps({'html': '<input name="sesskey" type="hidden" value="%s">' % v}),
    'multipart': 'Content-Disposition: form-data; name="password"\r\n\r\n%s\r\n--x' % v,
    'lines': 'name: password\nvalue: %s' % v,
    'xml': '<KEY name="token"><VALUE>%s</VALUE></KEY>' % v,
    'after-an-apostrophe': 'don\'t {"name":"password","value":"it\'s %s"}' % v,
    # Not readable as objects: nothing of them is shown.
    'unread-cut-off': '{"name":"password","metadata":{"a":1,"value":"%s"' % v,
    'unread-no-object': '"name":"password" ]] , "value":"%s"' % v,
}
os.makedirs(sys.argv[1])
for name, text in shapes.items():
    with open(os.path.join(sys.argv[1], name), 'w', newline='') as f:
        f.write(text + '\n')
PY
for shape in "$work"/shapes/*; do
  n="$(basename "$shape")"; want=0; case "$n" in unread-*) want=1 ;; esac
  python3 -I "$red" --text < "$shape" > "$work/shape.out" 2> /dev/null; check $? $want "Struktur $n: Text $([ $want = 0 ] && echo redigiert || echo verweigert)"
  python3 -I "$red" --stream < "$shape" >> "$work/shape.out"; check $? 0 "Struktur $n: Stream laeuft weiter"
  mkdir -p "$work/up"; cp "$shape" "$work/up/x.log"; bash "$withhold" "$work/up" > /dev/null 2>&1; cat "$work"/up/* >> "$work/shape.out" 2> /dev/null; rm -rf "$work/up"
  grep -q "SYNTH\|SHAPE" "$work/shape.out"; check $? 1 "Struktur $n: kein Fake-Wert in Text, Stream und Artefakt"
done
printf '{"name":"info","metadata":{"a":1},"value":"plain{value}"}\n' | python3 -I "$red" --text | grep -q 'plain{value}'; check $? 0 "Struktur: unbeteiligte Objekte bleiben lesbar"

# The job token is known by value only: --secret-env works for the stream as well.
printf 'x\nleak SYNTHJOBTOKEN0013 here\n' | GITHUB_TOKEN=SYNTHJOBTOKEN0013 python3 -I "$red" --secret-env GITHUB_TOKEN --stream > "$work/job.out"
grep -q "SYNTH" "$work/job.out"; check $? 1 "Stream-Filter: Job-Token am Wert erkannt"
# A filter that breaks publishes nothing and fails the pipe.
(set -o pipefail; python3 -I "$work/broken/redact_artifacts.py" --stream < "$work/multi.in" > "$work/brk.out"); check $? 3 "Stream-Filter kaputt: Pipe rot"
[ -s "$work/brk.out" ]; check $? 1 "Stream-Filter kaputt: nichts veroeffentlicht"
# The same objects as files on their way to an artefact.
cp "$work/multi.in" "$work/art/multi.log"; bash "$withhold" "$work/art/multi.log" > /dev/null 2>&1
if [ -e "$work/art/multi.log" ]; then grep -qE "SYNTH(OBJECT|NODEPRINT|REVERSED|HEADER|PASSWORD|ESCAPED)" "$work/art/multi.log"; check $? 1 "Artefakt mit mehrzeiligen Objekten ohne Fake-Wert"
else check 0 0 "Artefakt mit mehrzeiligen Objekten zurueckgehalten"; fi

# Load workflows: inputs and token (re-audit 23.12.).
params="$here/.github/load-params.sh"
num () { : > "$work/genv"; GITHUB_ENV="$work/genv" INPUT_VUS="$1" bash "$params" number VUS 1 100 > "$work/pout" 2>&1; echo $?; }
check "$(num 25)" 0 "Lastparameter: ganze Zahl angenommen"
check "$(cat "$work/genv")" "VUS=25" "Lastparameter: geprueft uebergeben"
for bad in "" 0 101 -1 1e3 "5;id" "5 6" $'5\nTOKEN=SYNTHINJECT' '$(id)' "5'"; do
  check "$(num "$bad")" 2 "Lastparameter abgewiesen: $(printf '%q' "$bad" | tr -d 'S')"
  [ -s "$work/genv" ]; check $? 1 "  und nichts uebernommen"
done
tok=SYNTHTOKEN0123456789abcdef0123456789
seed () { printf "export BASE_URL='%s'\nexport COURSEID='3'\nexport CMID='4'\nexport QUIZID='%s'\nexport TOKEN='%s'\n" "$1" "$2" "$3" > "$work/seed.env"; bash "$params" target "$work/seed.env" "$work/target.env" > "$work/pout" 2>&1; echo $?; }
check "$(seed http://127.0.0.1:8000 5 "$tok")" 0 "Lastziel: eigene Site angenommen"
check "$(sed -n 1p "$work/pout")" "::add-mask::$tok" "Token wird vor jeder anderen Ausgabe maskiert"
check "$(grep -c "$tok" "$work/pout")" 1 "Token steht sonst nirgends in der Ausgabe"
check "$(stat -c %a "$work/target.env" "$work/target.env.properties" | sort -u)" 600 "Parameterdateien nur fuer den eigenen Benutzer lesbar"
check "$(. "$work/target.env"; echo "$QUIZID $TOKEN")" "5 $tok" "k6-Parameterdatei vollstaendig"
check "$(seed https://moodle.example.org 5 "$tok")" 2 "fremde Site als Lastziel abgewiesen"
check "$(seed "http://127.0.0.1:8000/';id;'" 5 "$tok")" 2 "Shell-Zeichen im Ziel abgewiesen"
check "$(seed http://127.0.0.1:8000 '5;id' "$tok")" 2 "keine Zahl als Test-ID abgewiesen"
check "$(seed http://127.0.0.1:8000 5 'short')" 2 "ungueltiges Token abgewiesen"
grep -q "short" <(grep -v '^::add-mask::' "$work/pout"); check $? 1 "der abgewiesene Wert steht nicht im Log"

# What every workflow has to keep (issue #31): read-only token, pinned actions, no credentials left in
# the checkout, nothing a person or a branch name controls pasted into a script, no secret in outputs.
policy="$(python3 -I - "$here"/.github/workflows/*.yml <<'PY'
import re, sys
bad = []
for f in sys.argv[1:]:
    name = f.split('/')[-1]
    text = open(f).read()
    lines = text.split('\n')
    if not re.search(r'^permissions:\n  contents: read\n(?! )', text, re.M):
        bad.append(name + ': permissions')
    if re.search(r'^ +permissions:|write-all|pull_request_target|: write$', text, re.M):
        bad.append(name + ': mehr Rechte')
    for i, line in enumerate(lines):
        m = re.search(r'uses: *(\S+)', line)
        if m and not re.search(r'@[0-9a-f]{40}$', m.group(1)):
            bad.append('%s:%d ungepinnt' % (name, i + 1))
        if m and not re.search(r'# v?\d+\.\d+\.\d+$', line):
            bad.append('%s:%d ohne Versionsangabe' % (name, i + 1))
        if m and m.group(1).startswith('actions/checkout@') and 'persist-credentials: false' not in '\n'.join(lines[i:i + 5]):
            bad.append('%s:%d Zugangsdaten bleiben im Checkout' % (name, i + 1))
        if re.search(r'token|pass|secret|sesskey', line, re.I) and 'GITHUB_OUTPUT' in line:
            bad.append('%s:%d Geheimnis in GITHUB_OUTPUT' % (name, i + 1))
    # Everything that is not under env:/with:/if: and the like is script text.
    script = None
    for i, line in enumerate(lines):
        ind = len(line) - len(line.lstrip())
        if script is not None and line.strip() and ind <= script:
            script = None
        m = re.match(r'^( *)(?:- )?run:(.*)$', line)
        if m:
            script = ind
        if script is not None and re.search(r'\$\{\{\s*(github\.event|inputs|github\.(head_|base_)?ref|github\.token|secrets|steps\.\S*outputs)', line):
            bad.append('%s:%d Ausdruck im Skript' % (name, i + 1))
print('; '.join(bad))
PY
)"
check "$policy" "" "Workflow-Regeln: Rechte, Pinning, Checkout, keine eingesetzten Eingaben"

# Coverage gate (issue #32): the plugin's own files decide what a report has to contain. A small plugin
# with four files, and reports that are right, incomplete, empty, broken, foreign or outdated.
cov="$work/cov/local/stackmathgame"
mkdir -p "$cov/tools" "$cov/classes" "$cov/db" "$cov/lang/en" "$cov/tests"
cp "$here/tools/coverage_gate.php" "$cov/tools/"
printf "<?php\n\$plugin->component = 'local_stackmathgame';\n" > "$cov/version.php"
printf '<?php\nfunction a() {\n    $x = 1;\n    return $x;\n}\n' | tee "$cov/lib.php" "$cov/classes/a.php" "$cov/db/upgrade.php" > /dev/null
echo '<?php' | tee "$cov/lang/en/x.php" "$cov/tests/x_test.php" > /dev/null
entry () { echo "<file name=\"$cov/$1\"><line num=\"3\" type=\"stmt\" count=\"$2\"/><line num=\"${4:-4}\" type=\"stmt\" count=\"$3\"/><metrics statements=\"2\" coveredstatements=\"$(( ($2 > 0) + ($3 > 0) ))\"/></file>"; }
clover () {
  { echo "<?xml version=\"1.0\"?><coverage generated=\"$(( $(date +%s) + 10 ))\"><project>"; cat; echo '</project></coverage>'; } > "$work/clover.xml"
  php "$cov/tools/coverage_gate.php" "$work/clover.xml" --stamp="$cov" > /dev/null
}
gate () { php "$cov/tools/coverage_gate.php" "$work/clover.xml" "$@" > "$work/gate.out" 2>&1; echo $?; }
{ entry lib.php 1 1; entry classes/a.php 1 0; entry db/upgrade.php 0 0; } | clover
check "$(gate 50)" 0 "Coverage: vollstaendiger Report, 3 von 6 Statements"
grep -q "Statement-Abdeckung dieses Plugins: 50.00%" "$work/gate.out"; check $? 0 "Coverage: Statements als Statements ausgewiesen"
grep -q "Ohne jede Abdeckung durch PHPUnit (1): db/upgrade.php" "$work/gate.out"; check $? 0 "Coverage: unbelegte Datei wird genannt"
check "$(gate 51)" 1 "Coverage: unter dem Mindestwert rot"
{ entry lib.php 1 1; entry classes/a.php 1 1; } | clover
check "$(gate 50)" 2 "Coverage: fehlende Datei macht den Report unbrauchbar"
grep -q "Statements  50.00% (4/8)\|gesamt .*(4/" "$work/gate.out"; check $? 0 "Coverage: fehlende Datei zaehlt mit 0 im Nenner"
clover < /dev/null; check "$(gate 0)" 2 "Coverage: leerer Report unbrauchbar"
echo '<coverage><project><file' > "$work/clover.xml"; check "$(gate 0)" 2 "Coverage: abgeschnittener Report unbrauchbar"
rm "$work/clover.xml"; check "$(gate 0)" 2 "Coverage: fehlender Report unbrauchbar"
{ entry lib.php 1 1; entry classes/a.php 1 1; entry db/upgrade.php 1 1; entry classes/gone.php 1 1; } | clover
check "$(gate 0)" 2 "Coverage: Report eines anderen Stands (geloeschte Datei)"
{ entry lib.php 1 1 99; entry classes/a.php 1 1; entry db/upgrade.php 1 1; } | clover
check "$(gate 0)" 2 "Coverage: Report eines anderen Stands (Zeile hinter dem Dateiende)"
{ entry lib.php 1 1; entry classes/a.php 0 0; entry db/upgrade.php 1 1; } | clover
echo '{"gesamt":{"percent":90}}' > "$work/base.json"
check "$(gate 50 --baseline="$work/base.json")" 0 "Coverage: Rueckgang gegen die Baseline ist kein neues Gate"
grep -q "RUECKGANG gegen die Baseline: gesamt 66.67% statt 90.00%" "$work/gate.out"; check $? 0 "Coverage: Rueckgang wird gemeldet"

# Re-audit 2026122300 (#32): the right file names alone are no measurement, and the same line numbers alone
# are not the same source.
bare () { echo "<file name=\"$cov/$1\">$2</file>"; }
none='<metrics statements="0" coveredstatements="0"/>'
{ bare lib.php "$none"; bare classes/a.php "$none"; bare db/upgrade.php "$none"; } | clover
check "$(gate 0)" 2 "Coverage: alle Dateien genannt, nichts gemessen"
{ entry lib.php 1 1; bare classes/a.php "$none"; entry db/upgrade.php 0 0; } | clover
check "$(gate 50)" 0 "Coverage: einzelne Datei ohne Statements bleibt erlaubt"
{ entry lib.php 1 1; bare classes/a.php ''; entry db/upgrade.php 1 1; } | clover
check "$(gate 0)" 2 "Coverage: Datei ohne Zahlen"
{ entry lib.php 1 1; bare classes/a.php '<metrics statements="-2" coveredstatements="0"/>'; entry db/upgrade.php 1 1; } | clover
check "$(gate 0)" 2 "Coverage: negative Zahl"
{ entry lib.php 1 1; bare classes/a.php '<line num="3" type="stmt" count="0"/><metrics statements="1" coveredstatements="1"/>'; entry db/upgrade.php 1 1; } | clover
check "$(gate 0)" 2 "Coverage: abgedeckt laut Summe, nicht laut Zeilen"
{ entry lib.php 1 1; bare classes/a.php '<metrics statements="50" coveredstatements="50"/>'; entry db/upgrade.php 1 1; } | clover
check "$(gate 0)" 2 "Coverage: Summe ohne gemessene Zeilen"
{ entry lib.php 1 1; entry lib.php 1 1; entry classes/a.php 1 1; entry db/upgrade.php 1 1; } | clover
check "$(gate 0)" 2 "Coverage: Datei doppelt"
{ entry lib.php 0 0; entry classes/a.php 0 0; entry db/upgrade.php 0 0; } | clover
check "$(gate 0)" 2 "Coverage: kein einziges ausgefuehrtes Statement"
{ entry lib.php 1 1; entry classes/a.php 1 1; entry db/upgrade.php 1 1; } | clover
check "$(gate 50)" 0 "Coverage: gueltiger Report mit Stempel"
sed -i 's/\$x = 1;/$x = 2;/' "$cov/classes/a.php"
check "$(gate 50)" 2 "Coverage: gleich lange, andere Quelle"
grep -q "anderer Stand von: classes/a.php" "$work/gate.out"; check $? 0 "Coverage: abweichende Datei wird genannt"
sed -i 's/\$x = 2;/$x = 1;/' "$cov/classes/a.php"
check "$(gate 50)" 0 "Coverage: wieder derselbe Stand"
echo '<!-- x -->' >> "$work/clover.xml"; check "$(gate 50)" 2 "Coverage: Stempel eines anderen Reports"
rm "$work/clover.xml.source.json"; check "$(gate 50)" 2 "Coverage: Report ohne Stempel"

# The dependency list matches the sources it is made from (issue #31).
python3 -I "$here/tools/sbom.py" --check > /dev/null 2>&1; check $? 0 "SBOM ist aktuell"
# What a release package may contain (issue #33): built from a commit, checked before it is written.
rel="$work/rel"
mkdir -p "$rel" && (cd "$here" && tar -c --exclude=node_modules --exclude=.git --exclude=e2e-artifacts --exclude=e2e-report --exclude=test-results --exclude=dist .) | tar -x -C "$rel"
git -C "$rel" init -q
relcommit () { git -C "$rel" add -A 2>/dev/null; git -C "$rel" -c user.name=t -c user.email=t@t commit -q --allow-empty -m t; }
relcommit
build () { bash "$rel/tools/build_release.sh" HEAD "$work/dist" > "$work/rel.out" 2>&1; echo $?; }
check "$(build)" 0 "Release-Paket gebaut und geprueft"
first="$(cut -d' ' -f1 "$work"/dist/*.sha256)"; build > /dev/null
check "$(cut -d' ' -f1 "$work"/dist/*.sha256)" "$first" "gleicher Baum, gleiches ZIP"
check "$(unzip -Z1 "$(ls "$work"/dist/*.zip)" | cut -d/ -f1 | sort -u)" "stackmathgame" "ein Wurzelordner stackmathgame"
printf 'See `docs/NOWHERE.md`.\n' >> "$rel/README.md"; relcommit
check "$(build)" 1 "Verweis auf eine nicht ausgelieferte Datei: kein Paket"
git -C "$rel" reset -q --hard HEAD~1; echo "ghp_$(printf 'x%.0s' $(seq 1 30))" > "$rel/lang/en/leak.txt"; relcommit
check "$(build)" 1 "Token-Muster im Baum: kein Paket"
git -C "$rel" reset -q --hard HEAD~1; sed -i '/^\/tools /d' "$rel/.gitattributes"; relcommit
check "$(build)" 1 "Entwicklerwerkzeug im Paket: kein Paket"

# Installing the package (issue #33, re-audit 2026122300): php is a stub that answers like Moodle's scripts,
# or fails where $BREAK says; a failure of any step, a missing manifest or a wrong version is red.
git -C "$rel" reset -q --hard HEAD~1; build > /dev/null
pkgzip="$(ls "$work"/dist/*.zip)"; pkgver="$(basename "$pkgzip" .zip)"; pkgver="${pkgver##*_}"
mkdir -p "$work/phpbin" "$work/site/local"; cp "$pkgzip" "$pkgzip.sha256" "${pkgzip%.zip}.manifest.txt" "$work/"
cat > "$work/phpbin/php" <<'STUB'
#!/bin/bash
script="$(basename "$1")"
case "$script" in
  install_database.php) [ "$BREAK" = install ] && { echo "Fatal error"; exit 1; }; echo "Installation completed successfully." ;;
  upgrade.php)
    n=$(cat "$STUBDIR/upgrades" 2>/dev/null || echo 0); echo $((n + 1)) > "$STUBDIR/upgrades"
    [ "$BREAK" = upgrade ] && [ "$n" = 0 ] && { echo "Exception - local_stackmathgame"; exit 1; }
    [ "$BREAK" = again ] && [ "$n" = 1 ] && echo "-->local_stackmathgame"
    echo "No upgrade needed for the installed version" ;;
  cfg.php) case "$*" in
      *stackmathgamemode_rpg*) [ "$BREAK" = mode ] && { echo 2020010100; exit 0; }; [ "$BREAK" = gone ] && exit 3 ;; esac
    echo "$PKGVER" ;;
  check_database_schema.php) line="$(printf -- '-%.0s' $(seq 79))"
    case "$BREAK" in
      schema) printf '%s\nlocal_stackmathgame_profile\n * column '"'x'"' is missing\n%s\n' "$line" "$line"; exit 1 ;;
      foreign) printf '%s\nqtype_other\n * column '"'x'"' is missing\n%s\n' "$line" "$line"; exit 1 ;;
      schemadb) echo "Error: Database connection failed"; exit 1 ;;
      schemafatal) echo "PHP Fatal error:  Uncaught Error"; exit 255 ;;
    esac
    echo "Database structure is ok." ;;
esac
STUB
chmod +x "$work/phpbin/php"
inst () { rm -f "$work/upgrades"; BREAK="$1" STUBDIR="$work" PKGVER="$pkgver" SMG_ADMINPASS=x PATH="$work/phpbin:$PATH" \
  bash "$here/.github/install-release.sh" "$work/$(basename "$pkgzip")" "$work/site" "$2" > "$work/inst.out" 2>&1; echo $?; }
check "$(inst '' fresh)" 0 "Installation: vollstaendiges Paket, alles geprueft"
check "$(inst '' upgrade)" 0 "Upgrade: vollstaendiges Paket, alles geprueft"
check "$(inst install fresh)" 1 "Installation bricht ab: rot"
check "$(inst upgrade upgrade)" 1 "Upgrade bricht ab: rot, auch wenn ein zweiter Lauf gelaenge"
check "$(inst again upgrade)" 1 "zweiter Upgradelauf hat noch zu tun: rot"
check "$(inst mode upgrade)" 1 "Modus in anderer Version als im Paket: rot"
grep -q "stackmathgamemode_rpg: installiert ist 2020010100, im Paket $pkgver" "$work/inst.out"; check $? 0 "  und benannt"
check "$(inst gone upgrade)" 1 "Modus nicht installiert: rot"
check "$(inst schema upgrade)" 1 "Schemaabweichung im Plugin: rot"
check "$(inst schemadb upgrade)" 1 "Schemapruefung ohne Datenbank: rot statt Schema in Ordnung"
check "$(inst schemafatal upgrade)" 1 "Schemapruefung abgestuerzt: rot"
check "$(inst foreign upgrade)" 0 "Abweichung nur in fremden Tabellen: nicht diesem Paket angelastet"
grep -q "::warning::.*qtype_other" "$work/inst.out"; check $? 0 "  aber benannt"
mv "$work/$(basename "$pkgzip" .zip).manifest.txt" "$work/m"; check "$(inst '' upgrade)" 1 "ohne Manifest: rot"
sed '$d' "$work/m" > "$work/$(basename "$pkgzip" .zip).manifest.txt"; check "$(inst '' upgrade)" 1 "Manifest unvollstaendig: rot"
sed '3s/^./x/' "$work/m" > "$work/$(basename "$pkgzip" .zip).manifest.txt"; check "$(inst '' upgrade)" 1 "Manifest mit falscher Summe: rot"
mv "$work/m" "$work/$(basename "$pkgzip" .zip).manifest.txt"; mv "$work/$(basename "$pkgzip").sha256" "$work/s"
check "$(inst '' upgrade)" 1 "ohne Pruefsumme: rot"
mv "$work/s" "$work/$(basename "$pkgzip").sha256"; printf 'x' >> "$work/$(basename "$pkgzip")"
check "$(inst '' upgrade)" 1 "veraendertes Paket: rot"

# PHP for a Games-E2E dispatch: the declared matrix like the Dev CI, any other branch the minimum
# its own checkout declares (announced, not a gate), and no guess when there is nothing to read.
phpfor="$here/.github/php-for-moodle.sh"
check "$(bash "$phpfor" "$work/none" MOODLE_405_STABLE 2>/dev/null)" "php=8.2" "Games-PHP 4.5 wie Dev-CI"
check "$(bash "$phpfor" "$work/none" MOODLE_502_STABLE 2>/dev/null)" "php=8.4" "Games-PHP 5.2 wie Dev-CI"
mkdir -p "$work/m53/public/lib"
printf "<?php\nfunction f() {\n    \$minimumversion = '8.3.0';\n}\n" > "$work/m53/public/lib/phpminimumversionlib.php"
check "$(bash "$phpfor" "$work/none" MOODLE_503_STABLE 2>"$work/err")" "php=8.3" "Games-PHP 5.3 wie Dev-CI"
[ -s "$work/err" ]; check $? 1 "5.3 gehoert zur Matrix: keine Warnung"
check "$(bash "$phpfor" "$work/m53" MOODLE_504_STABLE 2>"$work/err")" "php=8.3" "Games-PHP einer neueren Linie aus ihrer eigenen Mindestversion"
grep -q "not in the declared support matrix" "$work/err"; check $? 0 "neuere Linie als Zusatzlauf ausserhalb der Matrix angekuendigt"
bash "$phpfor" "$work/none" MOODLE_504_STABLE > /dev/null 2>&1; check $? 1 "ohne lesbare Mindestversion rot statt geraten"
# PostgreSQL the same way: 16 for the matrix, 17 for 5.3, what the checkout requires for any other branch.
pgfor="$here/.github/postgres-for-moodle.sh"
check "$(bash "$pgfor" "$work/none" MOODLE_405_STABLE 2>/dev/null)" "image=postgres:16" "Games-PostgreSQL 4.5 wie ueberall"
check "$(bash "$pgfor" "$work/none" MOODLE_502_STABLE 2>/dev/null)" "image=postgres:16" "Games-PostgreSQL 5.2 wie ueberall"
mkdir -p "$work/m53/public/admin"
{
  echo '<COMPATIBILITY_MATRIX>'
  for v in 4.1:13 5.2:16 5.3:17; do
    printf '<MOODLE version="%s" requires="4.4">\n<VENDOR name="mariadb" version="10.11" />\n<VENDOR name="postgres" version="%s" />\n</MOODLE>\n' "${v%:*}" "${v#*:}"
  done
  echo '</COMPATIBILITY_MATRIX>'
} > "$work/m53/public/admin/environment.xml"
check "$(bash "$pgfor" "$work/m53" MOODLE_503_STABLE 2>/dev/null)" "image=postgres:17" "Games-PostgreSQL 5.3 wie in der CI-Matrix"
check "$(bash "$pgfor" "$work/m53" MOODLE_401_STABLE 2>/dev/null)" "image=postgres:16" "nie aelter als die Matrix"
bash "$pgfor" "$work/m53" MOODLE_504_STABLE > /dev/null 2>&1; check $? 1 "ohne lesbare Anforderung rot statt geraten"
# Jest runs even when the audit fails, and both decide the step.
for wf in moodle-plugin-ci-dev.yml moodle-plugin-ci-main.yml; do
  grep -q 'npm audit --audit-level=high 2>&1 | tee ../../../ci-logs/jest-audit.log || auditstatus=1' "$here/.github/workflows/$wf"
  check $? 0 "$wf: Audit stoppt Jest nicht"
  grep -q '\[ "\$auditstatus" = 0 \] && \[ "\$jeststatus" = 0 \]' "$here/.github/workflows/$wf"
  check $? 0 "$wf: Audit und Jest entscheiden gemeinsam"
done

exit $fail

#!/usr/bin/env bash
# Source-to-sink scan of the shipped PHP and JavaScript with tools/semgrep.yml (issue #32).
#   tools/static_scan.sh        needs semgrep (pip install semgrep==1.190.0); nothing leaves the machine
# First every rule has to find a deliberate violation and leave the safe counterpart next to it alone;
# only then is the plugin scanned. Exit 0 nothing found, 1 findings, 2 a rule does not work.
set -u
here="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
scan() { semgrep --config "$here/tools/semgrep.yml" --metrics off --disable-version-check --no-git-ignore --json --quiet "$@"; }

cat > "$work/case.php" <<'PHP'
<?php
$name = optional_param('name', '', PARAM_RAW);
$id = optional_param('id', 0, PARAM_INT);
$DB->get_records_sql("SELECT * FROM {x} WHERE name = '$name'"); // Expect smg-sql-injection.
$DB->get_records_sql("SELECT * FROM {x} WHERE id = $id"); // Safe: a number.
$DB->get_records_sql("SELECT * FROM {x} WHERE name = ?", [$name]); // Safe: a parameter.
$DB->delete_records_select('x', "name = '" . $name . "'"); // Expect smg-sql-injection.
echo '<b>' . $name . '</b>'; // Expect smg-xss.
echo '<b>' . s($name) . '</b>'; // Safe: escaped.
file_get_contents('/data/' . $name); // Expect smg-file-access.
unserialize($blob); // Expect smg-dangerous-call.
download_file_content('https://example.org/'); // Expect smg-external-request.
class demo {
    public static function execute(string $scene, int $cmid): array {
        global $DB;
        $DB->execute("DELETE FROM {x} WHERE scene = '$scene'"); // Expect smg-sql-injection.
        return [];
    }
}
PHP
cat > "$work/case.js" <<'JS'
el.innerHTML = answer; // Expect smg-dom-xss.
el.innerHTML = GameCore.escapeHtml(answer); // Safe: escaped.
el.textContent = answer; // Safe: text.
JS
scan "$work" > "$work/out.json" || { echo "semgrep did not run." >&2; exit 2; }
python3 -I - "$work" <<'PY' || exit 2
import json, os, re, sys
work = sys.argv[1]
want = set()
for name in ('case.php', 'case.js'):
    for number, line in enumerate(open(os.path.join(work, name)), 1):
        m = re.search(r'Expect (smg-[a-z-]+)', line)
        if m:
            want.add((name, number, m.group(1)))
got = {(os.path.basename(r['path']), r['start']['line'], r['check_id'].split('.')[-1])
       for r in json.load(open(os.path.join(work, 'out.json')))['results']}
if want != got:
    print('Regel-Selbsttest: nicht gefunden %s, faelschlich gefunden %s' % (sorted(want - got), sorted(got - want)))
    sys.exit(1)
print('Regel-Selbsttest: %d Verstoesse gefunden, alle sicheren Gegenstuecke in Ruhe gelassen.' % len(want))
PY
scan --exclude node_modules --exclude tests --exclude tools --exclude .github --exclude '*.min.js' "$here" > "$work/plugin.json" || exit 2
python3 -I - "$work/plugin.json" "$here" <<'PY'
import json, sys
data = json.load(open(sys.argv[1]))
for r in data['results']:
    print('%s:%d %s: %s' % (r['path'].replace(sys.argv[2] + '/', ''), r['start']['line'], r['check_id'].split('.')[-1],
                            r['extra']['lines'].strip()[:160]))
errors = [e for e in data['errors'] if e.get('level') == 'error']
print('%d Dateien geprueft, %d Funde, %d Analysefehler.' % (len(data['paths']['scanned']), len(data['results']), len(errors)))
sys.exit(2 if errors else (1 if data['results'] else 0))
PY

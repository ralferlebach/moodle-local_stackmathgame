#!/usr/bin/env python3
"""Redact session data from CI test artefacts before they are uploaded (issue #18, safe artefacts).

    python3 .github/redact_artifacts.py [--secret-env NAME ...] PATH [PATH ...]

The browser workflows run against a throw-away site that exists only for the job: the admin password
is the documented CI value, the participants are created by the seed script, and nothing productive
is on it. Their artefacts are still public to everybody who can read the repository's Actions, so
whatever looks like a credential is removed anyway:

  - Moodle session cookies (MoodleSession*), sesskey, web service tokens (wstoken/token),
    passwords in form posts and JSON, Authorization and Cookie/Set-Cookie header values - in any
    letter case, and in name/value objects whatever the order of their fields;
  - GitHub tokens by their prefixes (ghp_, gho_, ghs_, ghu_, ghr_, github_pat_).

It rewrites text files in place, and the text entries of zip archives (Playwright traces, the HTML
report's data) and of .gz files. Images and videos are left alone; they hold no request data.

Afterwards it scans everything again, including the archives, and fails if a pattern is left, if a
credential-like form no rule rewrites is found (a bearer or basic token, a session id in another
format), or if the value of any --secret-env variable (e.g. the job's GITHUB_TOKEN, passed in only
for this check) occurs anywhere. A failed scan means: do not upload.
"""

import argparse
import gzip
import io
import os
import re
import sys
import zipfile

R = '<redacted>'
# (name, regex, replacement). Values stop at the usual delimiters of URLs, headers, JSON and HTML.
# Header and cookie names whose values are credentials, in any case (HTTP header names are
# case-insensitive; HAR, traces and logs write them as they please).
SENSITIVE_NAMES = r'(?:authorization|proxy-authorization|cookie|set-cookie|x-moodle-sesskey|moodlesession[a-z0-9_]*|sesskey|wstoken|token|logintoken|password)'
# A JSON string, escaped quotes included.
JSTR = r'"(?:[^"\\]|\\.)*"'
RULES = [
    ('moodlesession', re.compile(r'(MoodleSession[A-Za-z0-9_]*=)[^;&"\'\s\\<>]+', re.I), r'\1' + R),
    ('sesskey', re.compile(r'(sesskey(?:%22%3A%22|"\s*:\s*"|\\"\s*:\s*\\"|=|%3D))[A-Za-z0-9]{6,}', re.I), r'\1' + R),
    ('logintoken', re.compile(r'(logintoken(?:=|"\s*:\s*"|%3D))[A-Za-z0-9]{8,}', re.I), r'\1' + R),
    ('wstoken', re.compile(r'((?:ws)?token(?:=|"\s*:\s*"|%3D))[A-Fa-f0-9]{16,}', re.I), r'\1' + R),
    ('password-form', re.compile(r'((?:^|[?&])password=)[^&\s"\']+', re.M | re.I), r'\1' + R),
    ('password-json', re.compile(r'("password"\s*:\s*")(?:[^"\\]|\\.)*', re.I), r'\1' + R),
    # Header lines of logs and dumps, whatever their case: the whole value goes.
    ('auth-line', re.compile(r'((?:^|[\s"\'{,])(?:proxy-)?authorization\s*:\s*)(?!' + re.escape(R) + r')[^\r\n"]+', re.M | re.I),
     r'\1' + R),
    ('cookie-line', re.compile(r'((?:^|[\s"\'{,])(?:set-)?cookie\s*:\s*)(?!' + re.escape(R) + r')[^\r\n"]+', re.M | re.I), r'\1' + R),
    # Headers as a JSON object ({"Authorization": "...", "cookie": "..."}), in any case.
    ('header-json', re.compile(r'("(?:proxy-)?authorization"\s*:\s*|"(?:set-)?cookie"\s*:\s*)"(?!' + re.escape(R) + r')(?:[^"\\]|\\.)*"', re.I),
     r'\1"' + R + '"'),
    # The same keys as Node and Python print objects ({ sesskey: 'x' }, {'password': 'x'}): any quotes.
    ('key-loose', re.compile(r'''(\b(?:sesskey|wstoken|token|logintoken|password|moodlesession[a-z0-9_]*)["']?\s*:\s*)(['"`])(?!'''
                             + re.escape(R) + r''')(?:(?!\2)[^\\\n]|\\.)+\2''', re.I), r'\1\2' + R + r'\2'),
    ('github-token', re.compile(r'\b(?:gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,})'), R),
]
# Name/value objects (HAR headers and cookies, Playwright traces, storage state): the value of a
# sensitive name is removed whatever the order of the fields, and in escaped JSON inside strings too.
PAIR_RULES = [
    ('pair-json', re.compile(r'\{[^{}]*?"name"\s*:\s*"' + SENSITIVE_NAMES + r'"[^{}]*?\}', re.I),
     re.compile(r'("value"\s*:\s*)' + JSTR)),
    ('pair-json-escaped', re.compile(r'\{[^{}]*?\\"name\\"\s*:\s*\\"' + SENSITIVE_NAMES + r'\\"[^{}]*?\}', re.I),
     re.compile(r'(\\"value\\"\s*:\s*)\\"(?:[^"\\]|\\\\.)*?\\"')),
    # As Node prints it: { name: 'sesskey', value: 'x' }.
    ('pair-loose', re.compile(r'''\{[^{}]*?\bname["']?\s*:\s*["'`]''' + SENSITIVE_NAMES + r'''["'`][^{}]*?\}''', re.I),
     re.compile(r'''(\bvalue["']?\s*:\s*)(?:"(?:[^"\\]|\\.)*"|'(?:[^'\\]|\\.)*'|`[^`]*`|[^\s,'"`{}]+)''')),
]
# Only searched for, after the redaction: forms no rule above rewrites. Found, the artefact is not
# published (fail closed) - a credential in an unknown format is still a credential.
SUSPECT = [
    ('bearer', re.compile(r'\bbearer\s+(?!' + re.escape(R) + r')[A-Za-z0-9._~+/=-]{12,}', re.I)),
    ('basic-auth', re.compile(r'\bbasic\s+(?!' + re.escape(R) + r')[A-Za-z0-9+/]{16,}={0,2}', re.I)),
    ('moodlesession-other', re.compile(r'moodlesession[a-z0-9_]*["\']?\s*[:=,]\s*["\']?(?!' + re.escape(R) + r')[a-z0-9]{20,}', re.I)),
]
# Media is never request data. Everything else is redacted when it decodes as text - trace resources
# (request and response bodies) are stored as .dat.
BINARY_EXT = {'.png', '.jpg', '.jpeg', '.gif', '.webp', '.webm', '.mp4', '.woff', '.woff2', '.ttf',
              '.otf', '.ico', '.pdf'}


def redact_text(text, counts):
    for name, rx, repl in RULES:
        text, n = rx.subn(repl, text)
        if n:
            counts[name] = counts.get(name, 0) + n
    for name, objrx, valuerx in PAIR_RULES:
        def scrub(m, valuerx=valuerx, name=name):
            quote = '\\"' if name.endswith('escaped') else '"'
            obj, k = valuerx.subn(lambda v: v.group(0) if R in v.group(0) else v.group(1) + quote + R + quote, m.group(0))
            if k:
                counts[name] = counts.get(name, 0) + k
            return obj
        text = objrx.sub(scrub, text)
    return text


def as_text(data):
    """Bytes as text if they decode as UTF-8 and look like text, else None."""
    if b'\x00' in data[:4096]:
        return None
    try:
        return data.decode('utf-8')
    except UnicodeDecodeError:
        return None


def redact_bytes(name, data, counts):
    """Returns redacted bytes for one file or archive entry."""
    low = name.lower()
    if low.endswith('.zip') or (data[:4] == b'PK\x03\x04' and not low.endswith(('.png', '.jpg', '.jpeg', '.webm'))):
        try:
            return redact_zip(data, counts)
        except zipfile.BadZipFile:
            return data
    if low.endswith('.gz'):
        return gzip.compress(redact_bytes(low[:-3], gzip.decompress(data), counts))
    if os.path.splitext(low)[1] in BINARY_EXT:
        return data
    text = as_text(data)
    if text is None:
        return data
    return redact_text(text, counts).encode('utf-8')


def redact_zip(data, counts):
    out = io.BytesIO()
    with zipfile.ZipFile(io.BytesIO(data)) as zin, zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as zout:
        for info in zin.infolist():
            content = zin.read(info.filename)
            if not info.is_dir():
                content = redact_bytes(info.filename, content, counts)
            zout.writestr(info, content)
    return out.getvalue()


def scan_bytes(name, data, secrets, hits):
    low = name.lower()
    if data[:4] == b'PK\x03\x04':
        try:
            with zipfile.ZipFile(io.BytesIO(data)) as z:
                for info in z.infolist():
                    if not info.is_dir():
                        scan_bytes(name + '!' + info.filename, z.read(info.filename), secrets, hits)
            return
        except zipfile.BadZipFile:
            pass
    if low.endswith('.gz'):
        try:
            scan_bytes(name[:-3], gzip.decompress(data), secrets, hits)
            return
        except OSError:
            pass
    for label, value in secrets:
        if value and value.encode() in data:
            hits.append((name, 'secret:' + label))
    text = as_text(data)
    if text is None:
        return
    for rname, rx, _ in RULES:
        for m in rx.finditer(text):
            if R not in m.group(0):
                hits.append((name, rname))
                break
    for rname, objrx, valuerx in PAIR_RULES:
        for m in objrx.finditer(text):
            for v in valuerx.finditer(m.group(0)):
                if R not in v.group(0):
                    hits.append((name, rname))
                    break
    for rname, rx in SUSPECT:
        if rx.search(text):
            hits.append((name, 'suspect:' + rname))


def files(paths):
    for p in paths:
        if os.path.isfile(p):
            yield p
        elif os.path.isdir(p):
            for root, _, names in os.walk(p):
                for n in names:
                    yield os.path.join(root, n)


def public_text(text, secrets):
    """Redacted text and the rules still found in it afterwards (empty: safe to show)."""
    counts, hits = {}, []
    clean = redact_text(text, counts)
    scan_bytes('text', clean.encode('utf-8'), secrets, hits)
    return clean, sorted({what for _, what in hits})


def filter_text(secrets):
    """--text: one diagnostic text from stdin, redacted to stdout - or nothing and exit 1.

    For what a test writes to a public place itself (the GitHub step summary, annotations, failure
    messages; issue #18, re-audit 22.12.2026): shown only when nothing is left after the redaction.
    """
    clean, left = public_text(sys.stdin.read(), secrets)
    if left:
        print('Abbruch: nach der Redaktion noch gefunden: %s' % ', '.join(left), file=sys.stderr)
        return 1
    sys.stdout.write(clean)
    return 0


# A line that stops in the middle of a credential: the key and its separator, with nothing or only the
# beginning of the value after it. What the next line starts with then belongs to it.
OPEN_VALUE = re.compile(r'''(?:\b(sesskey|(?:ws|login)?token|password|moodlesession[a-z0-9_]*|(?:proxy-)?authorization|(?:set-)?cookie)'''
                        r'''(?:["']|\\")?\s*(?:[:=]|%3D)\s*(?:["'`]|\\")?(?:(?:bearer|basic)\s*)?)([^\s"'`&,;}]*)\s*$''', re.I)
FULL_LENGTH = {'sesskey': 10, 'wstoken': 32, 'token': 32, 'logintoken': 32}
CONTINUED = re.compile(r'''^(\s*(?:["'`]|\\")?(?:(?:bearer|basic)\s+)?)([^\s"'`&,;}]+)''', re.I)
# How much output is held back at most while an object is still open.
HOLD_LINES, HOLD_CHARS = 200, 200000


class StreamRedactor:
    """A running job's output, redacted on its way to the public job log, in whole objects.

    A credential need not sit in one line: a printed object spreads its name and its value over
    several ({"name": "sesskey", / "value": "..."}), a header may break after its name, a chunk may
    end inside a value. Judged line by line none of those lines looks sensitive (re-audit
    23.12.2026). So output is held back while braces are open, or while a line stops in the middle
    of a credential, and judged as one block:

    - a block that is clean after the redaction is shown;
    - one that is not is withheld line by line where a single line can be blamed, as a whole
      otherwise - the marker names the rules, never the value;
    - a block that never closes is cut off at a limit; if it names a sensitive key it is withheld,
      because its value may be the part that is missing - and so is the block that follows it.
    """

    def __init__(self, secrets, out):
        self.secrets, self.out = secrets, out
        self.block, self.depth, self.size = [], 0, 0
        self.suspicious = False

    def feed(self, line):
        self.block.append(line)
        self.size += len(line)
        self.depth = max(0, self.depth + line.count('{') - line.count('}'))
        if self.depth or OPEN_VALUE.search(line) and self.partial(line):
            if len(self.block) < HOLD_LINES and self.size < HOLD_CHARS:
                return
            self.flush(cut=True)
            return
        self.flush()

    @staticmethod
    def partial(line):
        m = OPEN_VALUE.search(line)
        return bool(m) and len(m.group(2)) < FULL_LENGTH.get(m.group(1).lower(), 1)

    def flush(self, cut=False):
        if not self.block:
            return
        lines, self.block, self.size = self.block, [], 0
        names = re.compile(r'\b' + SENSITIVE_NAMES + r'\b', re.I)
        if cut or self.suspicious:
            sensitive = self.suspicious or any(names.search(line) for line in lines)
            self.suspicious = cut and sensitive
            if sensitive:
                self.withhold(['unvollstaendiges Objekt mit sensiblem Schluessel'], len(lines))
                return
        # The part of a value that a line break cut off.
        for i in range(len(lines) - 1):
            if self.partial(lines[i]):
                lines[i] = OPEN_VALUE.sub(lambda m: m.group(0)[:m.start(2) - m.start(0)] + (R if m.group(2) else '')
                                          + m.group(0)[m.end(2) - m.start(0):], lines[i])
                lines[i + 1] = CONTINUED.sub(lambda m: m.group(1) + R, lines[i + 1], count=1)
        clean, left = public_text(''.join(lines), self.secrets)
        if not left:
            self.show(clean)
        elif len(lines) == 1:
            self.withhold(left, 1)
        else:
            # Withheld as one: in an object the harmless-looking line may be the value.
            self.withhold(left, len(lines))

    def withhold(self, rules, n):
        what = 'Zeile' if n == 1 else '%d Zeilen' % n
        self.show('[%s zurueckgehalten: %s]\n' % (what, ', '.join(rules)))

    def show(self, text):
        self.out.write(text)
        self.out.flush()


def filter_stream(secrets):
    """--stream: a running job's output from stdin, redacted to stdout (StreamRedactor).

    Exit 0 when everything was handled: the job's verdict is the command's own exit code (run with
    pipefail), not this filter's. When the filter itself fails, nothing more is shown and the pipe
    fails with it.
    """
    red = StreamRedactor(secrets, sys.stdout)
    for line in sys.stdin:
        red.feed(line)
    red.flush(cut=red.depth > 0)
    return 0


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--secret-env', action='append', default=[])
    ap.add_argument('--scan-only', action='store_true')
    ap.add_argument('--text', action='store_true', help='redact stdin as one text; exit 1 if unclean')
    ap.add_argument('--stream', action='store_true', help='redact running output in whole objects; withhold what is unclean')
    ap.add_argument('paths', nargs='*')
    a = ap.parse_args()
    if a.text or a.stream:
        secrets = [(n, os.environ.get(n, '')) for n in a.secret_env]
        return filter_text(secrets) if a.text else filter_stream(secrets)
    if not a.paths:
        ap.error('paths are required unless --text or --stream is given')
    counts, nfiles = {}, 0
    if not a.scan_only:
        for f in files(a.paths):
            with open(f, 'rb') as fh:
                data = fh.read()
            new = redact_bytes(f, data, counts)
            if new != data:
                with open(f, 'wb') as fh:
                    fh.write(new)
                nfiles += 1
        print('Redigiert: %d Dateien; %s' % (nfiles, ', '.join('%s=%d' % kv for kv in sorted(counts.items())) or 'nichts gefunden'))
    secrets = [(n, os.environ.get(n, '')) for n in a.secret_env]
    for n, v in secrets:
        if not v:
            print('Hinweis: %s ist leer, Abgleich mit seinem Wert entfaellt.' % n)
    hits = []
    for f in files(a.paths):
        with open(f, 'rb') as fh:
            scan_bytes(f, fh.read(), secrets, hits)
    if hits:
        for name, what in hits[:50]:
            print('::error::Nicht redigiert (%s): %s' % (what, name))
        print('Abbruch: %d Fundstellen, Artefakte werden nicht hochgeladen.' % len(hits))
        return 1
    print('Scan sauber: keine Sitzungsdaten, Tokens oder Passwoerter in den Artefakten.')
    return 0


if __name__ == '__main__':
    sys.exit(main())

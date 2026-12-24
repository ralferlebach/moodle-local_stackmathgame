#!/usr/bin/env python3
"""Redact session data from CI test artefacts before they are uploaded (issue #18, safe artefacts).

    python3 .github/redact_artifacts.py [--secret-env NAME ...] PATH [PATH ...]

The browser workflows run against a throw-away site that exists only for the job: the admin password
is the documented CI value, the participants are created by the seed script, and nothing productive
is on it. Their artefacts are still public to everybody who can read the repository's Actions, so
whatever looks like a credential is removed anyway:

  - Moodle session cookies (MoodleSession*), sesskey, web service tokens (wstoken/token),
    passwords in form posts and JSON, Authorization and Cookie/Set-Cookie header values - in any
    letter case, and in name/value objects whatever the order of their fields, what is nested in
    them and which characters the value has;
  - GitHub tokens by their prefixes (ghp_, gho_, ghs_, ghu_, ghr_, github_pat_).

It rewrites text files in place, and the text entries of zip archives (Playwright traces, the HTML
report's data) and of .gz files. Images and videos are left alone; they hold no request data.

Afterwards it scans everything again, including the archives, and fails if a pattern is left, if a
credential-like form no rule rewrites is found (a bearer or basic token, a session id in another
format), an object that names a credential but cannot be read as one, or if the value of any --secret-env variable (e.g. the job's GITHUB_TOKEN, passed in only
for this check) occurs anywhere. A failed scan means: do not upload.
"""

import argparse
import gzip
import io
import json
import os
import re
import sys
import zipfile

R = '<redacted>'
# (name, regex, replacement). Values stop at the usual delimiters of URLs, headers, JSON and HTML.
# Header and cookie names whose values are credentials, in any case (HTTP header names are
# case-insensitive; HAR, traces and logs write them as they please).
SENSITIVE_NAMES = r'(?:authorization|proxy-authorization|cookie|set-cookie|x-moodle-sesskey|moodlesession[a-z0-9_]*|sesskey|wstoken|token|logintoken|password)'
RULES = [
    ('moodlesession', re.compile(r'(MoodleSession[A-Za-z0-9_]*=)[^;&"\'\s\\<>]+', re.I), r'\1' + R),
    ('sesskey', re.compile(r'(sesskey(?:%22%3A%22|"\s*:\s*"|\\"\s*:\s*\\"|=|%3D))[A-Za-z0-9]{6,}', re.I), r'\1' + R),
    ('logintoken', re.compile(r'(logintoken(?:=|"\s*:\s*"|%3D))[A-Za-z0-9]{8,}', re.I), r'\1' + R),
    ('wstoken', re.compile(r'((?:ws)?token(?:=|"\s*:\s*"|%3D))[A-Fa-f0-9]{16,}', re.I), r'\1' + R),
    ('password-form', re.compile(r'((?:^|[?&])password=)[^&\s"\']+', re.M | re.I), r'\1' + R),
    ('password-json', re.compile(r'("password"\s*:\s*")(?:[^"\\]|\\.)*', re.I), r'\1' + R),
    # Header lines of logs and dumps, whatever their case: the whole value goes.
    ('auth-line', re.compile(r'((?:^|[\s"\'{,])(?:proxy-)?authorization\s*:\s*)(?!\s*' + re.escape(R) + r')[^\r\n"]+', re.M | re.I),
     r'\1' + R),
    ('cookie-line', re.compile(r'((?:^|[\s"\'{,])(?:set-)?cookie\s*:\s*)(?!\s*' + re.escape(R) + r')[^\r\n"]+', re.M | re.I), r'\1' + R),
    # Headers as a JSON object ({"Authorization": "...", "cookie": "..."}), in any case.
    ('header-json', re.compile(r'("(?:proxy-)?authorization"\s*:\s*|"(?:set-)?cookie"\s*:\s*)"(?!' + re.escape(R) + r')(?:[^"\\]|\\.)*"', re.I),
     r'\1"' + R + '"'),
    # The same keys as Node and Python print objects ({ sesskey: 'x' }, {'password': 'x'}): any quotes.
    ('key-loose', re.compile(r'''(\b(?:sesskey|wstoken|token|logintoken|password|moodlesession[a-z0-9_]*)["']?\s*:\s*)(['"`])(?!'''
                             + re.escape(R) + r''')(?:(?!\2)[^\\\n]|\\.)+\2''', re.I), r'\1\2' + R + r'\2'),
    ('github-token', re.compile(r'\b(?:gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,})'), R),
]
# The same pair outside of an object: an HTML field, a multipart form, XML and "name: x / value: y" lines.
_SENS = r'(?:' + SENSITIVE_NAMES + r')'
PAIR_TEXT = [
    ('pair-html', re.compile(r'<[a-z][^<>]*\bname\s*=\s*(["\']?)' + _SENS + r'\1(?=[\s/>])[^<>]*>', re.I),
     re.compile(r'(\bvalue\s*=\s*)(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+)', re.I), '"'),
    ('pair-multipart', re.compile(r'form-data;\s*name=\\?"' + _SENS + r'\\?"[^\r\n\\]*(?:(?:\r?\n|\\r\\n|\\n)[A-Za-z-]+:[^\r\n\\]*)*(?:\r?\n|\\r\\n|\\n){2}[^\r\n\\]+', re.I),
     re.compile(r'((?:\r?\n|\\r\\n|\\n){2})[^\r\n\\]+$'), ''),
    ('pair-xml', re.compile(r'(?:<name>\s*' + _SENS + r'\s*</name>|<KEY\s+name="' + _SENS + r'"\s*>)\s*<value>[^<]+', re.I),
     re.compile(r'(<value>)[^<]+$', re.I), ''),
    ('pair-lines', re.compile(r'\bname\s*[:=]\s*' + _SENS + r'\s*[\r\n,;]+\s*value\s*[:=]\s*[^\r\n]+', re.I),
     re.compile(r'(\bvalue\s*[:=]\s*)[^\r\n]+$', re.I), ''),
]
# Objects and arrays are read, not matched (issue #18, re-audit 2026122300): a pattern that ends at the
# next brace misses a value with a brace in it, and one that stops at a nested object misses what follows.
SENSITIVE = re.compile(r'^' + SENSITIVE_NAMES + r'$', re.I)
MENTION = re.compile(SENSITIVE_NAMES, re.I)
NAME_KEYS = {'name', 'key'}
VALUE_KEYS = {'value', 'val', 'values', 'content', 'text', 'data', 'raw', 'defaultvalue'}
# What stays readable in an object named like a credential: what a cookie or a field is, never its value.
PLAIN_KEYS = NAME_KEYS | {'domain', 'path', 'expires', 'httponly', 'secure', 'samesite', 'type', 'id', 'kind'}
# A string starts at a quote that does not follow a letter or digit ("don't" is no string).
TOKEN = re.compile(r"""(?<![A-Za-z0-9\\])"(?:[^"\\\n]|\\.)*"|(?<![A-Za-z0-9\\])'(?:[^'\\\n]|\\.)*'"""
                   r"""|(?<![A-Za-z0-9\\])`(?:[^`\\]|\\.)*`|=>|[{}\[\]:,]""", re.S)
MAX_DEPTH = 8
# An object that names a credential, wherever it stands: every one must have been read as an object.
NAMED_ANYWHERE = re.compile(r"""\b(?:name|key)\b\\*["']?\s*(?::|=>)\s*\\*["'`]""" + SENSITIVE_NAMES + r"""\\*["'`]""", re.I)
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


class Node:
    """An object or array of a text: where it is, and its members as (key, start, end, children)."""

    def __init__(self, kind, start):
        self.kind, self.start, self.end = kind, start, None
        self.members, self.key, self.at, self.inner = [], None, start + 1, []

    def close_member(self, end):
        self.members.append((self.key, self.at, end, self.inner))
        self.key, self.at, self.inner = None, end + 1, []

    def children(self):
        return [child for member in self.members for child in member[3]] + self.inner


def bare(raw):
    """A key or value without the quotes, escaped ones included, and spaces around it."""
    return raw.strip('\\"\'` \t\r\n')


def read_structure(text):
    """The outermost objects and arrays of a text, and where those start that never close."""
    roots, stack = [], []
    for m in TOKEN.finditer(text):
        tok = m.group(0)
        if tok in '{[':
            stack.append(Node(tok, m.start()))
        elif tok in '}]':
            want = '{' if tok == '}' else '['
            if not any(node.kind == want for node in stack):
                continue
            # A bracket left open inside (prose, code) does not hide what surrounds it.
            while stack[-1].kind != want:
                left = stack.pop()
                stack[-1].inner.extend(left.children())
            node = stack.pop()
            node.close_member(m.start())
            node.end = m.end()
            (stack[-1].inner if stack else roots).append(node)
        elif stack:
            top = stack[-1]
            if tok == ',':
                top.close_member(m.start())
            elif tok in (':', '=>') and top.kind == '{' and top.key is None:
                top.key = bare(text[top.at:m.start()])
                top.at = m.end()
    for node in stack:
        roots.extend(node.children())
    return roots, [node.start for node in stack]


def named(text, node):
    """Whether an object says that it holds a credential: {name: 'sesskey', ...}."""
    return any(key is not None and key.lower() in NAME_KEYS and not inner and SENSITIVE.match(bare(text[a:b]))
               for key, a, b, inner in node.members)


def redact_structure(text):
    """The places (start, end) of the values that go, for every object and array in the text."""
    spans = []

    def leaves(member, everything):
        _, a, b, inner = member
        if inner:
            for child in inner:
                for m in child.members:
                    if everything or m[3] or (m[0] or '').lower() not in PLAIN_KEYS:
                        leaves(m, everything)
            return
        raw = text[a:b]
        value = raw.strip()
        if value in ('', 'true', 'false', 'null', 'None', 'True', 'False', 'undefined') or R in value:
            return
        lead = len(raw) - len(raw.lstrip())
        spans.append((a + lead, a + lead + len(value)))

    def walk(node):
        """Redact below a node; returns whether it or something in it is named like a credential."""
        own = node.kind == '{' and bool(named(text, node))
        # The first of several plain members names the others: ["sesskey", "x"].
        first = node.members[0] if node.kind == '[' and len(node.members) > 1 else None
        entry = first is not None and not first[3] and bool(SENSITIVE.match(bare(text[first[1]:first[2]])))
        found = own
        for i, member in enumerate(node.members):
            key = (member[0] or '').lower()
            if (own and key not in PLAIN_KEYS) or (entry and i > 0):
                leaves(member, False)
            elif key and SENSITIVE.match(key):
                leaves(member, True)
            else:
                for child in member[3]:
                    found = walk(child) or found
        if found and not own and node.kind == '{':
            for member in node.members:
                if (member[0] or '').lower() in VALUE_KEYS and not member[3]:
                    leaves(member, False)
        return found

    for root in read_structure(text)[0]:
        walk(root)
    return sorted(set(spans))


def string_content(tok):
    """What a string holds, one level of escapes undone; None when it is not a valid string."""
    if tok[0] != '"':
        return tok[1:-1].replace('\\' + tok[0], tok[0])
    try:
        return json.loads(tok, strict=False)
    except ValueError:
        return None


def redact_nested(text, counts, depth):
    """Text inside strings - escaped JSON, HTML in JSON - redacted after undoing one level of escapes."""
    out, at = [], 0
    for m in TOKEN.finditer(text):
        tok = m.group(0)
        if tok[0] not in '"\'`' or '\\' not in tok or not MENTION.search(tok):
            continue
        inner = string_content(tok)
        clean = None if inner is None else redact_text(inner, counts, depth + 1)
        if clean != inner:
            out += [text[at:m.start()], json.dumps(clean, ensure_ascii=False) if tok[0] == '"'
                    else tok[0] + clean.replace(tok[0], '\\' + tok[0]) + tok[0]]
            at = m.end()
    return ''.join(out) + text[at:]


def redact_text(text, counts, depth=0):
    if not MENTION.search(text) and 'gh' not in text and 'github_pat_' not in text:
        return text
    if depth < MAX_DEPTH and '\\' in text:
        text = redact_nested(text, counts, depth)
    out, at = [], 0
    for a, b in redact_structure(text):
        if a < at:
            continue
        # Quoted as the text around it quotes, so an escaped object stays one.
        quote = '\\"' if text.startswith('\\"', a) else text[a] if text[a] in '"\'`' else '"'
        out += [text[at:a], quote + R + quote]
        at = b
        counts['struktur'] = counts.get('struktur', 0) + 1
    text = ''.join(out) + text[at:]
    for name, rx, repl in RULES:
        text, n = rx.subn(repl, text)
        if n:
            counts[name] = counts.get(name, 0) + n
    for name, objrx, valuerx, quote in PAIR_TEXT:
        def scrub(m, valuerx=valuerx, name=name, quote=quote):
            obj, k = valuerx.subn(lambda v: v.group(0) if R in v.group(0) else v.group(1) + quote + R + quote, m.group(0))
            if k:
                counts[name] = counts.get(name, 0) + k
            return obj
        text = objrx.sub(scrub, text)
    return text


def unread(text, depth=0):
    """Whether a text names a credential in a structure that could not be read (fail closed)."""
    named_at = [m.start() for m in NAMED_ANYWHERE.finditer(text)]
    if not named_at:
        return False
    if depth >= MAX_DEPTH:
        return True
    whole = [(node.start, node.end) for node in read_structure(text)[0]]
    strings = [(m.start(), m.end(), m.group(0)) for m in TOKEN.finditer(text) if m.group(0)[0] in '"\'`' and '\\' in m.group(0)]
    for at in named_at:
        # Escaped JSON inside a string was read there: its own text says whether it was whole.
        held = next((tok for a, b, tok in strings if a < at < b), None)
        if held is not None:
            inner = string_content(held)
            if inner is None or unread(inner, depth + 1):
                return True
        elif not any(a <= at < b for a, b in whole):
            return True
    return False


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
    # What a second redaction would still change was not redacted.
    left = {}
    if redact_text(text, left) != text:
        hits.append((name, 'rest:' + ','.join(sorted(left)[:3])))
    if unread(text):
        hits.append((name, 'unlesbare Struktur mit sensiblem Namen'))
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
# Output that has named a credential outside of an object and not yet given its value (see PAIR_TEXT).
OPEN_PAIR = re.compile(r'(?:\bname\s*[:=]\s*["\']?' + SENSITIVE_NAMES + r'["\']?\s*[,;]?'
                       r'|form-data;\s*name="' + SENSITIVE_NAMES + r'"[^\n]*(?:\n[A-Za-z-]+:[^\n]*)*'
                       r'|<name>\s*' + SENSITIVE_NAMES + r'\s*</name>|<KEY\s+name="' + SENSITIVE_NAMES + r'"\s*>'
                       r'|<[a-z][^<>]*\bname\s*=\s*["\']?' + SENSITIVE_NAMES + r'\b[^<>]*)\s*$', re.I)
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
        self.block, self.depth, self.size, self.carried = [], 0, 0, 0
        self.suspicious = False

    def feed(self, line):
        self.block.append(line)
        self.size += len(line)
        # Braces inside strings open nothing: the block is read, not counted.
        if self.depth or '{' in line:
            # Objects cut off at the limit are still open: their braces stand for them.
            text = '{' * self.carried + ''.join(self.block)
            self.depth = sum(text[at] == '{' for at in read_structure(text)[1])
        if self.depth or OPEN_VALUE.search(line) and self.partial(line) or OPEN_PAIR.search(''.join(self.block[-6:])):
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
        lines, self.block, self.size, self.carried = self.block, [], 0, self.depth if cut else 0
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

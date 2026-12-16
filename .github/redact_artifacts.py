#!/usr/bin/env python3
"""Redact session data from CI test artefacts before they are uploaded (issue #18, safe artefacts).

    python3 .github/redact_artifacts.py [--secret-env NAME ...] PATH [PATH ...]

The browser workflows run against a throw-away site that exists only for the job: the admin password
is the documented CI value, the participants are created by the seed script, and nothing productive
is on it. Their artefacts are still public to everybody who can read the repository's Actions, so
whatever looks like a credential is removed anyway:

  - Moodle session cookies (MoodleSession*), sesskey, web service tokens (wstoken/token),
    passwords in form posts and JSON, Authorization and Cookie/Set-Cookie header values;
  - GitHub tokens by their prefixes (ghp_, gho_, ghs_, ghu_, ghr_, github_pat_).

It rewrites text files in place, and the text entries of zip archives (Playwright traces, the HTML
report's data) and of .gz files. Images and videos are left alone; they hold no request data.

Afterwards it scans everything again, including the archives, and fails if a pattern is left or if
the value of any --secret-env variable (e.g. the job's GITHUB_TOKEN, passed in only for this check)
occurs anywhere. A failed scan means: do not upload.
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
RULES = [
    ('moodlesession', re.compile(r'(MoodleSession[A-Za-z0-9_]*=)[^;&"\'\s\\<>]+'), r'\1' + R),
    ('cookie-json', re.compile(r'("name"\s*:\s*"MoodleSession[A-Za-z0-9_]*"\s*,\s*"value"\s*:\s*")[^"]*'), r'\1' + R),
    ('sesskey', re.compile(r'(sesskey(?:%22%3A%22|"\s*:\s*"|\\"\s*:\s*\\"|=|%3D))[A-Za-z0-9]{6,}'), r'\1' + R),
    ('logintoken', re.compile(r'(logintoken(?:=|"\s*:\s*"|%3D))[A-Za-z0-9]{8,}'), r'\1' + R),
    ('wstoken', re.compile(r'((?:ws)?token(?:=|"\s*:\s*"|%3D))[A-Fa-f0-9]{16,}'), r'\1' + R),
    ('password-form', re.compile(r'((?:^|[?&])password=)[^&\s"\']+', re.M), r'\1' + R),
    ('password-json', re.compile(r'("password"\s*:\s*")[^"]*'), r'\1' + R),
    ('auth-header', re.compile(r'("name"\s*:\s*"(?:Authorization|authorization)"\s*,\s*"value"\s*:\s*")[^"]*'), r'\1' + R),
    ('auth-line', re.compile(r'((?:^|\s)Authorization:\s*)\S.*', re.M), r'\1' + R),
    ('github-token', re.compile(r'\b(?:gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,})'), R),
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


def files(paths):
    for p in paths:
        if os.path.isfile(p):
            yield p
        elif os.path.isdir(p):
            for root, _, names in os.walk(p):
                for n in names:
                    yield os.path.join(root, n)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--secret-env', action='append', default=[])
    ap.add_argument('--scan-only', action='store_true')
    ap.add_argument('paths', nargs='+')
    a = ap.parse_args()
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

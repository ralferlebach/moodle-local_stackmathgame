#!/usr/bin/env python3
"""Write docs/sbom.cdx.json: every component the plugin needs, bundles or is built and tested with (issue #31).

usage: python3 -I tools/sbom.py [--check]

Read from what actually decides the versions: version.php (required plugins), the npm lockfiles (test
tools, with licence and integrity as npm recorded them), the workflows (actions with their commit,
moodle-plugin-ci, JMeter) and .github/start-db.sh (database images). --check writes nothing and exits
1 when the file is not what this script would write. CycloneDX 1.5; no time stamp, so that the same
sources always give the same file.
"""
import glob
import json
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, 'docs', 'sbom.cdx.json')
# Licences the sources themselves do not state in a readable place, looked up in each project.
PLUGINS = {
    'qtype_stack': ('maths/moodle-qtype_stack', 'GPL-3.0-or-later', 'required'),
    'qbehaviour_stackmathgame': ('ralferlebach/moodle-qbehaviour_stackmathgame', 'GPL-3.0-or-later', 'required'),
    'filter_shortcodes': ('branchup/moodle-filter_shortcodes', 'GPL-3.0-or-later', 'required'),
}
OPTIONAL = {
    'block_xp': ('FMCorz/moodle-block_xp', 'GPL-3.0-or-later'),
    'block_stash': ('FMCorz/moodle-block_stash', 'GPL-3.0-or-later'),
    'local_stackmatheditor': ('ralferlebach/moodle-local_stackmatheditor', 'GPL-3.0-or-later'),
}
ACTIONS = {
    'actions/checkout': 'MIT', 'actions/setup-node': 'MIT', 'actions/cache': 'MIT', 'actions/upload-artifact': 'MIT',
    'shivammathur/setup-php': 'MIT', 'grafana/setup-k6-action': 'Apache-2.0',
}


def read(*parts):
    with open(os.path.join(ROOT, *parts), encoding='utf-8') as handle:
        return handle.read()


def component(name, version, licence, scope, group, purl, **extra):
    comp = {'type': extra.pop('type', 'library'), 'bom-ref': purl, 'name': name, 'version': version, 'purl': purl,
            'scope': scope, 'properties': [{'name': 'stackmathgame:use', 'value': group}]}
    if licence:
        comp['licenses'] = ([{'expression': licence}] if re.search(r' (OR|AND) |\(', licence)
                            else [{'license': {'id': licence}}])
    comp.update(extra)
    return comp


def main():
    comps = {}

    def add(comp):
        known = comps.setdefault(comp['bom-ref'], comp)
        if known is not comp:
            uses = {p['value'] for c in (known, comp) for p in c['properties']}
            known['properties'] = [{'name': 'stackmathgame:use', 'value': use} for use in sorted(uses)]

    version = read('version.php')
    own = re.search(r"version\s*=\s*(\d+)", version).group(1)
    for name, minimum in re.findall(r"'(\w+)'\s*=>\s*(\d+)", version):
        repo, licence, _ = PLUGINS[name]
        add(component(name, '>=' + minimum, licence, 'required', 'runtime', 'pkg:github/%s' % repo))
    for name, (repo, licence) in OPTIONAL.items():
        add(component(name, '*', licence, 'optional', 'runtime (optional)', 'pkg:github/%s' % repo))

    for tool in ('jest', 'playwright'):
        lock = json.loads(read('tests', tool, 'package-lock.json'))
        for path, package in sorted(lock['packages'].items()):
            if not path:
                continue
            name = package.get('name') or path.split('node_modules/')[-1]
            purl = 'pkg:npm/%s@%s' % (name.replace('@', '%40'), package['version'])
            extra = {}
            if package.get('integrity', '').startswith('sha512-'):
                import base64
                extra['hashes'] = [{'alg': 'SHA-512', 'content': base64.b64decode(package['integrity'][7:]).hex()}]
            add(component(name, package['version'], package.get('license'), 'excluded', 'test (%s)' % tool, purl, **extra))

    for path in sorted(glob.glob(os.path.join(ROOT, '.github', 'workflows', '*.yml'))):
        text = open(path, encoding='utf-8').read()
        for repo, sha, tag in re.findall(r'uses: *([\w./-]+)@([0-9a-f]{40}) # (\S+)', text):
            add(component(repo, tag, ACTIONS[repo], 'excluded', 'CI', 'pkg:github/%s@%s' % (repo, sha)))
        for number in re.findall(r'moodlehq/moodle-plugin-ci ci (\S+)', text):
            add(component('moodlehq/moodle-plugin-ci', number, 'GPL-3.0-or-later', 'excluded', 'CI',
                          'pkg:composer/moodlehq/moodle-plugin-ci@' + number))
        for number in re.findall(r'apache-jmeter-([\d.]+)\.tgz', text):
            sha = re.search(r'sha=([0-9a-f]{128})', text).group(1)
            add(component('apache-jmeter', number, 'Apache-2.0', 'excluded', 'CI (load test)',
                          'pkg:generic/apache-jmeter@' + number, type='application',
                          hashes=[{'alg': 'SHA-512', 'content': sha}]))
        for digest in re.findall(r'postgres@(sha256:[0-9a-f]{64})', text):
            add(component('postgres', digest, 'PostgreSQL', 'excluded', 'CI (coverage)', 'pkg:oci/postgres@' + digest,
                          type='container'))
    for name, tag in re.findall(r'IMAGE=\$\{2:-(\w+):([\w.]+)\}', read('.github', 'start-db.sh')):
        add(component(name, tag, 'PostgreSQL' if name == 'postgres' else 'GPL-2.0-only', 'excluded', 'CI',
                      'pkg:oci/%s?tag=%s' % (name, tag), type='container'))

    bom = {
        'bomFormat': 'CycloneDX', 'specVersion': '1.5', 'version': 1,
        'metadata': {'component': {'type': 'application', 'bom-ref': 'local_stackmathgame', 'name': 'local_stackmathgame',
                                   'version': own, 'licenses': [{'license': {'id': 'GPL-3.0-or-later'}}]}},
        'components': [comps[key] for key in sorted(comps)],
    }
    text = json.dumps(bom, indent=1, ensure_ascii=False) + '\n'
    if '--check' in sys.argv[1:]:
        current = open(OUT, encoding='utf-8').read() if os.path.exists(OUT) else ''
        if current != text:
            print('docs/sbom.cdx.json ist nicht aktuell: python3 tools/sbom.py', file=sys.stderr)
            return 1
        print('SBOM aktuell: %d Komponenten.' % len(comps))
        return 0
    with open(OUT, 'w', encoding='utf-8') as handle:
        handle.write(text)
    unlicensed = [c['name'] for c in comps.values() if 'licenses' not in c]
    print('%d Komponenten geschrieben.%s' % (len(comps), ' Ohne Lizenzangabe: ' + ', '.join(unlicensed) if unlicensed else ''))
    return 0


sys.exit(main())

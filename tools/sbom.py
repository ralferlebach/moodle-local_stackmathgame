#!/usr/bin/env python3
"""Write docs/sbom.cdx.json: every component the plugin needs, bundles or is built and tested with (issue #31).

usage: python3 -I tools/sbom.py [--check]

Read from what actually decides the versions: version.php (required plugins), the npm lockfiles (test
tools, with licence and integrity as npm recorded them), the workflows (actions with their commit,
moodle-plugin-ci, JMeter, k6), .github/start-db.sh (database images) and tools/toolchain.json: the versions
behind names this repository cannot resolve - the Moodle lines, the plugins from other repositories, Maxima,
what moodle-plugin-ci installs - with the date they were looked up. A tool a workflow installs that the list
does not have is an error. Moodle's own build packages are not copied: the Moodle components name its
lockfiles with checksum and size, which are the complete list. What a single run used is in its manifest
(.github/run_manifest.py). --check writes nothing and exits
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
    chain = json.loads(read('tools', 'toolchain.json'))
    missing = []
    minimum = dict(re.findall(r"'(\w+)'\s*=>\s*(\d+)", version))
    missing += ['Plugin ' + name for name in minimum if name not in [p['name'] for p in chain['plugins']]]

    def note(comp, **facts):
        comp['properties'] += [{'name': 'stackmathgame:' + key, 'value': str(value)} for key, value in facts.items() if value]
        return comp

    for plugin in chain['plugins']:
        comp = component(plugin['name'], plugin['version'], plugin['licence'], plugin['scope'], plugin['use'],
                         'pkg:github/%s@%s' % (plugin['repo'], plugin['commit']))
        add(note(comp, minimum=minimum.get(plugin['name']), resolved=chain['resolved']))
    for line in chain['moodle']:
        comp = component('moodle', line['release'], line['licence'], 'required', 'runtime (%s)' % line['branch'],
                         'pkg:github/moodle/moodle@' + line['commit'], type='application')
        comp['externalReferences'] = [{
            'type': 'bom', 'url': 'https://github.com/moodle/moodle/blob/%s/%s' % (line['commit'], lock['file']),
            'comment': '%d packages: Moodle\'s libraries for tests and builds' % lock['packages'],
            'hashes': [{'alg': 'SHA-256', 'content': lock['sha256']}]} for lock in line['locks']]
        add(note(comp, resolved=chain['resolved']))
    for package in chain['moodle-plugin-ci']:
        add(component(package['name'], package['version'], package['licence'], 'excluded', 'CI (moodle-plugin-ci)',
                      'pkg:composer/%s@%s' % (package['name'], package['version'])))
    for tool in chain['tools']:
        add(note(component(tool['name'], tool['version'], tool['licence'],
                           'required' if tool['use'].startswith('runtime') else 'excluded', tool['use'], tool['purl'],
                           type='application'), note=tool.get('note')))
    declared = {(tool['name'].split('/')[-1], tool['version']) for tool in chain['tools']}
    branches = {line['branch'] for line in chain['moodle']}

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
        for number in re.findall(r'k6-version: *[\'"]?([\d.]+)', text):
            add(component('k6', number, 'AGPL-3.0-only', 'excluded', 'CI (load test)', 'pkg:github/grafana/k6@v' + number,
                          type='application'))
        # Whatever else a workflow installs or tests on has to be in tools/toolchain.json.
        for name, number in re.findall(r'\b(phpstan|semgrep)(?::|==)([\d.]+)', text):
            if (name, number) not in declared:
                missing.append('%s %s (%s)' % (name, number, os.path.basename(path)))
        missing += ['Moodle %s (%s)' % (b, os.path.basename(path))
                    for b in sorted(set(re.findall(r'MOODLE_\d+_STABLE', text)) - branches)]
        for packages in re.findall(r'apt-get install -y --no-install-recommends ([a-z0-9 -]+)', text):
            missing += ['apt %s (%s)' % (p, os.path.basename(path)) for p in packages.split()
                        if p.replace('-share', '') not in {name for name, _ in declared}]
        for digest in re.findall(r'postgres@(sha256:[0-9a-f]{64})', text):
            add(component('postgres', digest, 'PostgreSQL', 'excluded', 'CI (coverage)', 'pkg:oci/postgres@' + digest,
                          type='container'))
    for name, tag in re.findall(r'(?:POSTGRES|MARIADB)=(\w+):([\w.]+)', read('.github', 'start-db.sh')):
        add(component(name, tag, 'PostgreSQL' if name == 'postgres' else 'GPL-2.0-only', 'excluded', 'CI',
                      'pkg:oci/%s?tag=%s' % (name, tag), type='container'))

    if missing:
        print('In tools/toolchain.json fehlt: ' + '; '.join(sorted(set(missing))), file=sys.stderr)
        return 1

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

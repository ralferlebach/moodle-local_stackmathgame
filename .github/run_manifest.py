#!/usr/bin/env python3
"""What one CI run was actually made with (issue #31): python3 -I .github/run_manifest.py MOODLE_DIR [OUT.json]

docs/sbom.cdx.json lists what is declared: minimum versions, pinned tools, lockfiles. The Moodle plugins
under test come from the default branches of their repositories and the database image from a moving tag, so
which commit and which digest a run used is known only to the run. This writes it down: Moodle and every
plugin the tests need with version and commit, PHP, database, Maxima, Node, and the checksums of the
lockfiles that decided the rest. What cannot be found out is written as null, never guessed.
"""
import glob
import hashlib
import json
import os
import re
import subprocess
import sys

PLUGINS = {
    'qtype_stack': ('question/type/stack', 'moodle-qtype_stack'),
    'qbehaviour_adaptivemultipart': ('question/behaviour/adaptivemultipart', 'moodle-qbehaviour_adaptivemultipart'),
    'qbehaviour_dfexplicitvaildate': ('question/behaviour/dfexplicitvaildate', 'moodle-qbehaviour_dfexplicitvaildate'),
    'qbehaviour_dfcbmexplicitvaildate': ('question/behaviour/dfcbmexplicitvaildate', 'moodle-qbehaviour_dfcbmexplicitvaildate'),
    'qbehaviour_stackmathgame': ('question/behaviour/stackmathgame', 'moodle-qbehaviour_stackmathgame'),
    'qbank_importasversion': ('question/bank/importasversion', 'moodle-qbank_importasversion'),
    'filter_shortcodes': ('filter/shortcodes', 'moodle-filter_shortcodes'),
    'block_xp': ('blocks/xp', 'moodle-block_xp'),
    'block_stash': ('blocks/stash', 'moodle-block_stash'),
    'local_stackmatheditor': ('local/stackmatheditor', 'moodle-local_stackmatheditor'),
}


def run(*cmd, cwd=None):
    try:
        done = subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, timeout=60)
        return done.stdout.strip() or None if done.returncode == 0 else None
    except (OSError, subprocess.TimeoutExpired):
        return None


def commit(folder):
    return run('git', 'rev-parse', 'HEAD', cwd=folder) if os.path.isdir(os.path.join(folder, '.git')) else None


def first(text, pattern):
    found = re.search(pattern, text or '')
    return found.group(1) if found else None


def noted(repo):
    """The commit git-clone-retry.sh printed for a repository ("... repo branch sha"), if this workflow keeps them."""
    path = os.path.join(os.environ.get('RUNNER_TEMP', ''), 'sibling-shas.txt')
    text = open(path, encoding='utf-8').read() if os.path.isfile(path) else ''
    return first(text, re.escape(repo) + r'(?:\.git)?\s.*?([0-9a-f]{40})')


def main():
    moodle = os.path.abspath(sys.argv[1])
    code = os.path.join(moodle, 'public') if os.path.isfile(os.path.join(moodle, 'public', 'version.php')) else moodle
    version = open(os.path.join(code, 'version.php'), encoding='utf-8').read()
    plugins = {}
    for name, (path, repo) in PLUGINS.items():
        source = os.path.join(code, path, 'version.php')
        if not os.path.isfile(source):
            continue
        cloned = [d for d in glob.glob(os.path.join(os.path.dirname(moodle), 'moodle-plugin-ci-plugins', '*')) if d.endswith(repo)]
        plugins[name] = {
            'version': first(open(source, encoding='utf-8').read(), r'\$plugin->version\s*=\s*(\d+)'),
            'commit': (commit(cloned[0]) if cloned else None) or noted(repo),
        }
    images = {}
    for name in ('smg-postgres', 'smg-mariadb'):
        image = run('docker', 'inspect', '--format', '{{.Config.Image}}', name)
        if image:
            images[image] = run('docker', 'image', 'inspect', '--format', '{{index .RepoDigests 0}}', image)
    locks = {}
    for lock in ('composer.lock', 'npm-shrinkwrap.json'):
        path = os.path.join(moodle, lock)
        if os.path.isfile(path):
            with open(path, 'rb') as handle:
                locks['moodle/' + lock] = hashlib.sha256(handle.read()).hexdigest()
    manifest = {
        'plugin': os.environ.get('GITHUB_SHA'),
        'run': os.environ.get('GITHUB_RUN_ID'),
        'moodle': {'release': first(version, r"\$release\s*=\s*'([^']+)'"),
                   'commit': commit(moodle) or noted('moodle/moodle')},
        'plugins': plugins,
        'php': run('php', '-r', 'echo PHP_VERSION;'),
        'database': images or None,
        'maxima': first(run('maxima', '--version'), r'([\d.]+)'),
        'node': run('node', '--version'),
        'runner': first(run('sh', '-c', '. /etc/os-release; echo "$PRETTY_NAME"'), r'(.+)'),
        'lockfiles': locks,
    }
    text = json.dumps(manifest, indent=1)
    if len(sys.argv) > 2:
        with open(sys.argv[2], 'w', encoding='utf-8') as handle:
            handle.write(text + '\n')
    print(text)


main()

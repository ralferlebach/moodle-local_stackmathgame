#!/usr/bin/env python3
"""Targeted mutation check of the guards that must not fail silently (issue #32).

usage: python3 tools/mutate.py MOODLE_ROOT [NAME ...]

Each mutant below takes one guard out of the installed copy of the plugin (never the repository) and
runs the tests that are responsible for it; they must fail. A mutant that survives means the guard could
be removed without anybody noticing. The original file is put back after every run, whatever happens. No
percentage and no gate: the list names the places where a silent fault costs points, rewards or privacy.
Exit 0 when every mutant was caught, 1 when one survived, 2 when the list no longer fits the code.
"""
import os
import re
import subprocess
import sys

P = 'local/stackmathgame/'
# name: (file, original text (must occur exactly once), replacement, PHPUnit filter)
MUTANTS = {
    'foreign-attempt': ('classes/local/service/attempt_guard.php',
                        "(int)$attemptobj->get_userid() !== (int)$USER->id || !$attemptobj->is_own_attempt()", 'false',
                        'runtime_endpoints_security_test'),
    'finished-attempt': ('classes/local/service/attempt_guard.php', '$attemptobj->is_finished()', 'false',
                         'runtime_endpoints_security_test|read_endpoints_test'),
    'slot-not-offered': ('classes/local/service/attempt_guard.php', 'if (!$playable)', 'if (false)',
                         'runtime_endpoints_security_test|page_group_resolver_test|read_endpoints_test'),
    'activity-context': ('classes/external/api.php', '\\core_external\\external_api::validate_context($context);', '',
                         'entry_points_test'),
    'label-right': ('classes/game/quiz_settings_service.php',
                    "!has_capability('local/stackmathgame:managelabels', $context)", 'false', 'label_rights_test'),
    'artwork-for-guests': ('classes/local/packaging/design_assets.php', ' || isguestuser()', '', 'entry_points_test'),
    'site-home-leaderboard': ('classes/shortcodes.php', '=== (int)SITEID', '=== SITEID', 'leaderboard_scope_test'),
    'award-every-solve': ('classes/external/submit_answer.php', '$firstsolve = $cannext && !$wassolved;',
                          '$firstsolve = $cannext;', 'stack_submit_test|reward_logic_test|bridge_firstsolve_test'),
    'debt-of-another-solve': ('classes/local/integration/stash_bridge.php', 'if (!self::is_this_debt($scene, $expected))',
                              'if (false)', 'reward_identity_test|grant_ledger_test'),
    'paid-twice': ('classes/local/integration/stash_bridge.php',
                   "            if (!empty($scene['grants']['stash'])) {\n                return ['final' => true, 'result' => null];",
                   "            if (false) {\n                return ['final' => true, 'result' => null];",
                   'reward_identity_test|grant_ledger_test'),
    'quantity-of-today': ('classes/local/integration/stash_bridge.php', "$plan['quantity'] = $bound['quantity'];", '',
                          'reward_identity_test'),
    'changed-item-paid': ('classes/local/integration/stash_bridge.php', 'if ($changed) {', 'if (false) {',
                          'reward_identity_test|grant_ledger_test'),
    'migration-later-step': ('db/upgradelib.php', 'if ($at > $time) {', 'if (false) {', 'scene_attribution_test'),
    'migration-wrong-is-solved': ('db/upgradelib.php', '$mark === null || $mark < 0.999', 'false', 'scene_attribution_test'),
    'migration-no-attempt': ('db/upgradelib.php', "            return 'noattempt';", "            return 'noquestion';",
                             'scene_attribution_test'),
    'migration-other-attempt': ('db/upgradelib.php', "(int)$attempt->timestart < $time && (!$finished || $finished >= $time) ? '' : 'notopen'",
                                "''", 'scene_attribution_test'),
    'migration-lost-record': ('db/upgradelib.php', "count($proofs) === 1 && $found['count'] !== $submissions", 'false',
                              'scene_attribution_test'),
    'old-debt-of-today': ('classes/local/integration/stash_bridge.php', "(int)$card->timemodified >= $solvedat", 'false',
                          'reward_identity_test'),
    'design-limit': ('classes/local/service/encounter_schema.php', '!in_array((int)$limit, self::LIMITS, true)', 'false',
                     'encounter_schema_test'),
    'svg-script': ('classes/local/packaging/design_assets.php', '!self::svg_is_safe($content)', 'false',
                   'uploaded_design_package_test|design_assets_test'),
}


def main():
    if len(sys.argv) < 2:
        sys.exit(__doc__)
    root = os.path.abspath(sys.argv[1])
    code = os.path.join(root, 'public') if os.path.isdir(os.path.join(root, 'public', 'local')) else root
    names = sys.argv[2:] or list(MUTANTS)
    survived, broken = [], []
    for name in names:
        path, old, new, tests = MUTANTS[name]
        target = os.path.join(code, P, path)
        with open(target, encoding='utf-8') as handle:
            source = handle.read()
        if source.count(old) != 1:
            print('%-26s passt nicht mehr zum Code (%d Treffer)' % (name, source.count(old)))
            broken.append(name)
            continue
        try:
            with open(target, 'w', encoding='utf-8') as handle:
                handle.write(source.replace(old, new))
            if subprocess.run(['php', '-l', target], capture_output=True).returncode:
                print('%-26s ergibt keinen gueltigen Code' % name)
                broken.append(name)
                continue
            run = subprocess.run(['vendor/bin/phpunit', '--testsuite', 'local_stackmathgame_testsuite', '--stop-on-failure',
                                  '--stop-on-error', '--filter', tests], cwd=root, capture_output=True, text=True)
        finally:
            with open(target, 'w', encoding='utf-8') as handle:
                handle.write(source)
        first = re.search(r'^1\) (\S+)', run.stdout, re.M)
        if run.returncode in (1, 2) and first:
            print('%-26s entdeckt von %s' % (name, first.group(1).split('\\')[-1]))
        elif run.returncode == 0 and 'OK' in run.stdout:
            print('%-26s UEBERLEBT (%s)' % (name, tests))
            survived.append(name)
        else:
            print('%-26s ohne Ergebnis: %s' % (name, run.stdout.strip().split('\n')[-1][:120]))
            broken.append(name)
        sys.stdout.flush()
    print('%d Mutanten, %d entdeckt, %d ueberlebt, %d nicht pruefbar.'
          % (len(names), len(names) - len(survived) - len(broken), len(survived), len(broken)))
    return 2 if broken else (1 if survived else 0)


sys.exit(main())

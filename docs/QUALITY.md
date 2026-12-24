# Coverage, static analysis, mutation (issue #32)

None of this is a new merge gate. The one threshold that existed, 50 % of the plugin's PHP statements, is
unchanged; whether there should be others - per language, for the critical parts - is the maintainer's
decision, for which `tools/coverage-baseline.json` gives the figures.

## Coverage

**PHP.** `tests/coverage.php` covers everything productive: classes, library, page scripts, settings,
database definition and upgrades, backup/restore, CLI. `tools/coverage_gate.php` compares a Clover report
with the files the plugin really has:

* a productive file missing from the report counts with 0 covered statements **and** makes the report
  unusable (exit 2), as does an empty, broken or outdated report, a file without figures or named twice,
  figures that do not match the lines listed for the file, and a report that measured nothing at all;
* a report counts only with its stamp (`REPORT.source.json`), written right after the run with `--stamp`: the
  report's checksum, commit, run, and the checksum of every productive file that was measured. One file that
  differs from the code judged makes the report unusable, even with the same lines;
* it reports statements (Clover's own metric) and lines separately, per area, and which files no PHPUnit
  test touches. Branches are not measured: pcov does not record them, Xdebug would, at many times the
  run time;
* it names areas that fell behind the baseline by more than half a point.

PHPUnit counts a line only for the classes a test declares with `@covers`. Code that merely runs along - an
event class, the observer - shows less than was executed; the figure is a lower bound, not an estimate.

What is left out, and why, is a list in the script itself: language files (compared key by key and
placeholder by placeholder in `static_checks_test`), `version.php`, tests, developer tools. The page
scripts (`studio.php`, `flow.php`, `quiz_settings.php`) show 0 %: PHPUnit cannot open pages, Behat and
Playwright do, without measuring coverage.

```bash
php admin/tool/phpunit/cli/util.php --buildcomponentconfigs
vendor/bin/phpunit -c local/stackmathgame/phpunit.xml --coverage-clover clover.xml     # with pcov in php.ini
php local/stackmathgame/tools/coverage_gate.php clover.xml --stamp=local/stackmathgame
php local/stackmathgame/tools/coverage_gate.php clover.xml 50 --baseline=local/stackmathgame/tools/coverage-baseline.json
```

**JavaScript.** `cd tests/jest && npm run coverage`: statements, branches, functions and lines of every AMD
source, sources without any Jest test counted with 0. The same stamp, and the maps of statements, functions and
branches with their counters have to fit the source. No threshold.

## Static analysis

* **PHPStan level 5** (`tools/phpstan.neon`) with Moodle loaded. What is ignored is written there one by one
  with its reason; there is no baseline file that hides findings.
* **Source to sink** (`tools/semgrep.yml`, run by `tools/static_scan.sh`): request and web service
  parameters reaching SQL text, HTML, file paths or `innerHTML`; calls the plugin has no use for (`eval`,
  `exec`, `unserialize`, requests to other servers). The script first proves on deliberate violations
  that every rule still works.
* phpcs (Moodle), PHPDoc, ESLint, PHPMD and PHPCPD run in CI as before.

`.github/workflows/quality-deep.yml` runs coverage, PHPStan and the scan weekly and on demand and keeps
the raw reports as an artefact.

## Mutation

`python3 tools/mutate.py /path/to/moodle` takes one guard at a time out of an installed copy - the owner
of an attempt, the label right, the once-only ledger, the evidence rules of the migration - and runs the
tests responsible for it. Each has to fail. The list is short on purpose: it names the places where a
silent fault would cost points, rewards or privacy; a percentage over all code would mostly measure
string constants. Run it after changes to those places; a survivor needs a test, not a comment.

A bug fix is additionally shown to fail on the code before it (the "counter-proofs" in the session notes).

## Public badges

Coveralls, OpenSSF Scorecard and Best Practices are not set up. They describe a public branch, not a
working state, and need decisions and accounts of the maintainer; nothing here claims them.

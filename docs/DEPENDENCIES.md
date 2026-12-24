# Dependencies

What the plugin needs, what it is built and tested with, and where each comes from. The complete list with
versions, licences and checksums is `docs/sbom.cdx.json` in the
[repository](https://github.com/ralferlebach/moodle-local_stackmathgame) (CycloneDX, written by
`tools/sbom.py`; CI refuses a list that does not match the sources). Each entry says what it is used for:
`runtime`, `runtime (optional)`, `test` or `CI`. The list and a run are two things:

* **Declared and resolved** (SBOM): what the lockfiles, workflows and `tools/toolchain.json` name - the test tools
  package by package, what moodle-plugin-ci installs, PHPStan, Semgrep, vnu-jar, k6, JMeter, Maxima, the
  database images, the four Moodle lines and every plugin with the version and commit of the date noted.
  Moodle's own build and test packages are not copied; each Moodle entry points to its lockfiles at that
  commit, with checksum and number of packages. Semgrep's Python packages are resolved by pip at run time.
* **Used in a run** (`run-manifest.json`, printed in the log and part of the artefacts of the PHPUnit jobs): Moodle
  and plugin commits, PHP, Maxima, Node, the digest of the database image. Plugins and images move with
  every run, so only the run can say.

## Runtime

| Component | Needed | Oldest version tested | Licence |
|---|---|---|---|
| Moodle | yes | 4.5 (2024100700); tested on 4.5, 5.0, 5.2, 5.3 | GPL-3.0-or-later |
| [qtype_stack](https://github.com/maths/moodle-qtype_stack) | yes | 2026111800 (4.15.0) | GPL-3.0-or-later |
| [qbehaviour_stackmathgame](https://github.com/ralferlebach/moodle-qbehaviour_stackmathgame) | yes | 2026090229 (0.5.1) | GPL-3.0-or-later |
| [filter_shortcodes](https://github.com/branchup/moodle-filter_shortcodes) | yes | 2026102000 (1.2.0) | GPL-3.0-or-later |
| [block_xp](https://github.com/FMCorz/moodle-block_xp) | no | 2026100302 (21.1) | GPL-3.0-or-later |
| [block_stash](https://github.com/FMCorz/moodle-block_stash) | no | 2019112800 (1.3.2) | GPL-3.0-or-later |
| [local_stackmatheditor](https://github.com/ralferlebach/moodle-local_stackmatheditor) | no | 1.3 (see README, "Maths input editors") | GPL-3.0-or-later |

`version.php` asks for the oldest *tested* versions of the required plugins. An older one may work; nobody
has checked. qtype_stack brings requirements of its own (Maxima, further question behaviours) - see its
documentation.

**Nothing is bundled.** The package contains no third-party library, so there is no `thirdpartylibs.xml`.
The code derived from Malte Neugebauer's prototype (MIT) is named in `README.md`, the artwork in
`docs/ASSET_PROVENANCE.md` and `mode/*/packages/*/LICENSE.txt`. The plugin contacts no other server;
STACK talks to its own Maxima, and a site's MathJax setting may load MathJax from elsewhere (the game
settings page says so when it does).

## Build and test (never part of the package)

* **AMD builds**: Moodle's own Grunt with the lockfile of Moodle 4.5.
* **Jest** (`tests/jest`) and **Playwright** (`tests/playwright`): exact versions in the lockfiles,
  installed with `npm ci`; `npm audit` runs in CI.
* **moodle-plugin-ci** 4.5.13, a fixed version.
* **GitHub Actions**: pinned to a commit, the version behind it as a comment. The jobs have read access
  to the repository only, and the checkout leaves no credentials behind.
* **JMeter**: downloaded with a checksum written down in the workflow; **k6**, **PHPStan**, **Semgrep**: fixed
  versions. **Database images**: PostgreSQL 16 and MariaDB 10.11, for Moodle 5.3 PostgreSQL 17 and MariaDB 11.4
  (`.github/start-db.sh`); the coverage job uses a fixed digest.
* **Plugins under test** come from the default branch of their repositories - on purpose, so that a
  change over there is noticed. Each run logs the commit it used.

Dependabot (`.github/dependabot.yml`) proposes updates of actions and npm packages weekly.

## Advisories that were looked at

Looked at on 23 December 2026. None of this is part of the package or runs on a site. What limits the damage in
CI, whoever's code is tested: a job runs on a machine that exists for this job only, its token can read this
public repository and nothing else, no secret is configured, `pull_request_target` is not used, the checkout
leaves no credentials. A pull request may still bring hostile files, so "our own sources" is no argument;
what remains is that such a job could give a wrong result about that pull request or use up its own time.

**`tests/jest`, `tests/playwright`:** `npm audit` 0 findings.

**`vnu-jar` 23.4.11**, [GHSA-fccg-7w3p-w66f](https://github.com/advisories/GHSA-fccg-7w3p-w66f) / CVE-2025-15104
(moderate, up to 26.1.11, no fixed version named): the HTML checker can be made to request addresses of an
attacker's choice. Installed by moodle-plugin-ci (`moodle-local_ci`), used by the Mustache lint: a local Java
process that is given the rendered templates as text. A template from a pull request reaches it; it would get
requests from the runner to the outside, where there is nothing to reach but what the runner may see anyway.
Accepted until moodle-plugin-ci ships a fixed one; the version is in the SBOM, so an update shows up there.

**Moodle's own tools** (`npm-shrinkwrap.json`, installed with `npm ci` by moodle-plugin-ci for AMD builds and
linting). `npm audit` counts packages, not problems here: 104 on Moodle 4.5 (15 critical, 68 high), 119 on 5.3 (20
critical, 73 high). By the tool that brings them in (a package can belong to several):

| Tool | Packages 4.5 / 5.3 | Runs in this CI? | Input | Assessment |
|---|---|---|---|---|
| `hugo-bin`, `hugo-lunr-indexer` | 20, 5 / 20, 5 | only their installation: `hugo-bin` downloads and unpacks a program while `npm ci` runs | the release archive of Hugo from GitHub, over HTTPS | The one group whose weak spots (unpacking, download) are really exercised. The archive is Hugo's, not a pull request's. Belongs to Moodle; accepted, looked at with every Moodle line. |
| `grunt`, `eslint`, `stylelint`, `glob`, Babel, Rollup, Terser, `sass` | 11, 6, 14, 4, 7, 1, 3, 4 / 11, 6, 14, 4, 8, 1, 3, 4 | yes | the plugin's JavaScript and CSS | Mostly patterns that take very long, and code generation from hostile source. Hits the job of that pull request only; the committed builds are compared byte by byte with a build of the checked-in source, and AMD is not built from a fork for a release. Accepted. |
| `gherkin-lint` | 9 / 9 | yes, over the Behat features | the plugin's `.feature` files | As above. |
| `shifter`, `jshint`, `@xmldom/xmldom` | 34, 6, 1 / 32, 6, 1 | no: the plugin has no YUI modules | – | Installed, not executed. |
| `jest`, `ts-jest` (Moodle's own) | – / 19, 3 | no: this plugin's Jest has its own lockfile | – | Installed, not executed. |
| `jsdoc`, `jsdoc-to-markdown`, `docdash`, `inquirer`, `grunt-contrib-watch`, `npm-run-all`, `cross-env` and other single tools | up to 12 each | no | – | For work on Moodle itself. |

Fixing these is up to Moodle; overriding versions here would mean building with other tools than Moodle does.
What would change the assessment: a finding that acts during installation without a hostile package, a secret or
write access in one of these workflows, or a plugin release built from a pull request.

Look again with every update of moodle-plugin-ci, of a Moodle line, or when Dependabot reports something:
`npm audit` in a Moodle checkout, `python3 tools/sbom.py` here.

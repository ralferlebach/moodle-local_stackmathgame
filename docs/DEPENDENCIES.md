# Dependencies

What the plugin needs, what it is built and tested with, and where each comes from. The complete list with
versions, licences and checksums is `docs/sbom.cdx.json` in the
[repository](https://github.com/ralferlebach/moodle-local_stackmathgame) (CycloneDX, written by
`tools/sbom.py`; CI refuses a list that does not match the sources).

## Runtime

| Component | Needed | Oldest version tested | Licence |
|---|---|---|---|
| Moodle | yes | 4.5 (2024100700); tested on 4.5, 5.0, 5.2 | GPL-3.0-or-later |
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
* **JMeter**: downloaded with a checksum written down in the workflow. **Database images**: PostgreSQL
  16 and MariaDB 10.11, the digest used is in the log of each run; the coverage job uses a fixed digest.
* **Plugins under test** come from the default branch of their repositories - on purpose, so that a
  change over there is noticed. Each run logs the commit it used.

Dependabot (`.github/dependabot.yml`) proposes updates of actions and npm packages weekly.

## Advisories that were looked at

| Advisory | Where | Assessment |
|---|---|---|
| [GHSA-fccg-7w3p-w66f](https://github.com/advisories/GHSA-fccg-7w3p-w66f) (moderate), `vnu-jar` ≤ 26.1.11, server-side request forgery | `vnu-jar` 23.4.11, installed by moodle-plugin-ci (`moodlehq/moodle-local_ci`) in every CI job; the "1 moderate severity vulnerability" in the install log | The HTML checker is used by the Mustache lint only: started as a local Java process on the runner, fed with this repository's own templates, no address from outside, gone with the job. Its server is not reachable by anybody else, and the job's token can only read a public repository. **Not exploitable here; not shipped.** A fixed version has to come from moodle-plugin-ci (its lockfile pins 23.4.11); replacing the jar by hand would mean testing with a tool nobody else uses. Checked again with every moodle-plugin-ci update. |
| Findings of `npm audit` in Moodle's own `npm-shrinkwrap.json` | Moodle's build tools (Grunt, YUI) used to build AMD in CI | Belong to Moodle; the tools process this repository's own sources, and their output is compared byte by byte with the committed builds. Nothing of them is shipped. |
| `tests/jest`, `tests/playwright` | test tools | `npm audit`: 0 findings on 23 December 2026. |

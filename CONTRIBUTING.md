# Contributing

Bug reports and pull requests are welcome at
<https://github.com/ralferlebach/moodle-local_stackmathgame>. Security problems: see `SECURITY.md`.

* Branch from `develop`; `main` only receives finished states.
* Raise `$plugin->version` with every change to the database, AMD modules, language strings or
  services, and describe the change in `docs/CHANGELOG.md`.
* AMD sources (`amd/src`, `mode/*/amd/src`) are committed together with their builds, made with the
  Grunt of the oldest supported Moodle. `tools/check_amd_fresh.sh` checks this.
* Moodle Coding Style and PHPDoc without warnings; English and German strings with the same keys and
  placeholders.
* A bug fix comes with a test that fails without it. Tests are not skipped, loosened or retried to
  get a green run.
* No real names, tokens, addresses or course data in code, tests, logs or screenshots.

`docs/ENTWICKLUNGSUMGEBUNG.md` describes the local environment and the checks (German),
`docs/QUALITY.md` the coverage, static analysis and mutation checks.

New dependencies: open an issue first. Actions are pinned to a commit, npm packages by lockfile, and
everything is listed in `docs/DEPENDENCIES.md` and `docs/sbom.cdx.json` (`python3 tools/sbom.py`).

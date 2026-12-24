# Security

## Reporting a vulnerability

Please do **not** open a public issue with the details.

1. On GitHub, use **Security → Report a vulnerability** of
   [this repository](https://github.com/ralferlebach/moodle-local_stackmathgame/security). The report
   is visible to the maintainer only.
2. If that button is not offered, open an ordinary issue that says only that you have something
   security-related to report, without any detail; the maintainer will arrange a private way.

Helpful: the plugin version (`version.php`), the Moodle version, the role needed, the steps, and what
an attacker gains. Please test on a site of your own and never with other people's data.

The plugin is maintained by one person. There is no guaranteed response time; a report is answered as
soon as possible, a confirmed problem is fixed in `develop` first and named in the changelog once a
fixed version is available.

## Supported versions

Only the latest version is maintained. Moodle versions: 4.5, 5.0, 5.2 and 5.3, see "Moodle release
support" in `README.md`.

## What the plugin relies on

* Moodle's session, login, capability and context checks; every entry point and what guards it is
  listed in `docs/ENTRYPOINTS.md`.
* `qtype_stack` and its Maxima connection for marking. Problems in those plugins belong to their own
  projects.
* The plugin itself contacts no external service and bundles no third-party library
  (`docs/DEPENDENCIES.md`).

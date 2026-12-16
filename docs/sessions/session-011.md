# Session 011 — CI-Lauf auf `e7ddbeb7` rot: Docker Hub verweigert jeden Pull

**Status:** abgeschlossen
**Version:** 2026121600 (unverändert; nur CI, Tests und Doku geändert)
**Ausgangsstand:** `develop` bei `e7ddbeb7` (= Tree `5c81b70b` aus Session 010).
Nichts gepusht oder committet.

---

## Auftrag

„CI vollständig fixen!“ – mit drei Rohlogs vom 16.12.2026: Dev-CI (`logs_134887722363`),
Collaboration-Suite (`logs_134887995307`), E2E Games (`logs_134888131698`).

## Befund

In keinem der drei Läufe ist Plugin-Code geprüft worden. Jeder Job mit Datenbank brach im Schritt
„Initialize containers“ ab, vor seinem ersten eigenen Schritt:

```
/usr/bin/docker pull postgres:16
Error response from daemon: Head "https://registry-1.docker.io/v2/library/postgres/manifests/16":
unauthorized: incorrect username or password
##[error]Docker pull failed with exit code 1
```

Docker Hub hat den anonymen Pull eines öffentlichen Images abgewiesen (dreimal, GitHubs eigene
Wiederholung). Betroffen: PHPUnit (3 Zellen), Behat, Code-Analyse, Quality, JS/Jest, Collaboration,
E2E Games. Grün waren die beiden Jobs ohne Container: Stale files (die Löschung von
`.last-run.json` greift) und PHP lint.

Zweite Abhängigkeit von Docker Hub, im Log noch nicht sichtbar: Behat startet über moodle-plugin-ci
einen Selenium-Container (`selenium/standalone-chrome:4`), ebenfalls von Docker Hub.

## Entscheidungen

- **Datenbank als Schritt statt Service-Container.** Service-Container ziehen nur von Docker Hub und
  nur einmal; ein abgewiesener Pull beendet den Job, bevor irgendetwas protokolliert werden kann.
  `.github/start-db.sh` zieht das offizielle Image vom ersten Spiegel, der es liefert:
  `mirror.gcr.io` (Googles Spiegel von Docker Hub), dann `public.ecr.aws` (Amazon ECR Public), zuletzt
  Docker Hub, je zwei Versuche. Danach wartet es, bis die Datenbank über TCP antwortet. Ports, Benutzer
  und Einstellungen wie bisher. Im Log stehen jeder Versuch und das verwendete Image samt Digest. Beide
  Spiegel liefern denselben Digest wie das Original (`postgres:16` → `sha256:a58e0deb…` bei GCR und ECR).
  Verworfen: Docker-Hub-Zugangsdaten als Secret (neues Geheimnis, gleiche Abhängigkeit) und Datenbanken
  per apt (andere Versionen als bisher, ECR/GCR sind näher am bisherigen Stand).
- **Behat ohne Selenium-Container.** Das Runner-Image bringt Google Chrome und den passenden chromedriver
  mit (`$CHROMEWEBDRIVER`). `.github/start-behat-browser.sh` startet chromedriver (Port 4444) und den
  PHP-Server der Behat-Site (8000). moodle-plugin-ci läuft mit `MOODLE_START_BEHAT_SERVERS=NO`. Den Host
  und die Headless-Fähigkeiten setzen `MOODLE_BEHAT_WDHOST` und `MOODLE_BEHAT_CHROME_CAPABILITIES` beim
  Install. So läuft Behat lokal seit Wochen.
- **Moodle-5.2-Deprecations in Tests.** Auf 5.2 lief PHPUnit lokal zum ersten Mal: 460/460, aber 3
  Notices durch `course_delete_module()`/`duplicate_module()` (deprecated in 5.2, MDL-86856). Die Tests
  nutzen dort die Format-Actions (`classes/tests/course_actions.php`), sonst weiter die globalen
  Funktionen.

## Geänderte Dateien (gegen `e7ddbeb7`)

`.github/start-db.sh` (neu), `.github/start-behat-browser.sh` (neu), alle sechs Workflows (Services
entfernt, Startschritt; Behat-Schritt und Install-Umgebung in dev/main), `tests/ci/ci_tools_test.sh`
(15 neue Prüfungen mit Docker-Stub), `classes/tests/course_actions.php` (neu),
`tests/unit/lifecycle_test.php`, `tests/unit/scene_identity_test.php`, `docs/CHANGELOG.md`, diese Datei.

## Belege

| Lauf | Ergebnis |
|---|---|
| Behat-Job der Dev-CI Schritt für Schritt nachgestellt (`CI-1216b-behat-job-emulation`) | frische Arbeitskopie, Datenbank über `start-db.sh`, moodle-plugin-ci install, Behat über chromedriver: **37/37 Szenarien, 447/447 Schritte** |
| Datenbankstart mit echten Pulls (`CI-1216b-start-db-*`) | PostgreSQL, MariaDB, eigener Login (Browser-Workflows), Digest-gepinnt (Coverage), nur ECR: alle grün |
| CI-Selbsttest (`CI-1216b-tools-selftest`) | 33/33 (18 bisher + 15 neu: verweigernde Registry, keine liefert, Wartezeit, Limit, Login, Digest) |
| PHPUnit Moodle 5.2/PostgreSQL, ganze Suite (`PHPUNIT-pg52-full`) | 460 Tests, 2308 Assertions, OK, 0 übersprungen; danach Notices behoben (`PHPUNIT-1216b-pg52-*`: 0 Notices) |
| Geänderte Testklassen auf 4.5/PG, 5.0/MariaDB, 5.2/PG (`PHPUNIT-1216b-*`) | je 14 Tests OK |
| actionlint, Shell-Syntax, phplint, Codechecker, PHPDoc, phpcpd (`GATE-1216b-*`) | grün |

## Grenzen

- Die GitHub-Runner selbst kann ich nicht starten: Ob Docker Hub dort wieder zieht, ist für den Fix
  unerheblich, weil es nur noch die letzte Quelle ist.
- Die Nachstellung weicht an zwei Stellen vom Runner ab (im Log genannt): Chrome-Binary in den
  Fähigkeiten benannt (lokal ist der Standard-Chrome neuer als chromedriver) und Moodles npm-Pakete aus
  der CI-gleichen Site (der Sandbox-Proxy verweigert ein GitHub-Tarball). Behat nutzt kein Node.
- PHPUnit auf 5.2 lief lokal mit PHP 8.3; die CI-Zelle nutzt PHP 8.4.

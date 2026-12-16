# Session 010 — Re-Audit 15.12.2026 auf `2d87a383` (#5, #9, #14–#16, #18, #20–#24, #27–#30)

**Status:** abgeschlossen (Ergebnisse unten; offene Punkte und Blocker am Ende)
**Version:** 2026121600 (Release bleibt 0.9.0; Versionsnummer tagesaktuell)
**Ausgangsstand:** `develop` bei `2d87a383` (= 2026121500, Tree `dd3aaa39`).
**Konstellationen der Läufe:**
Moodle 4.5.17 (Build 20261207) · PHP 8.3.6 · PostgreSQL 16.15 — Entwicklungssite, PHPUnit 9.6, Behat,
Playwright, Races;
CI-gleiche Sites: frischer `MOODLE_405_STABLE`-Klon (Head 6c9700dc, 4.5.17+ Build 20261215), `npm ci` nach
Moodles Shrinkwrap, Geschwister wie in der Vorrunde, dazu `local_stackmatheditor` main (1.3.0, 16c0d624);
eine zweite frische Kopie (`moodle-e2e`) für den E2E-Games-Workflow mit Neuinstallation je Lauf;
Moodle 5.0.12 (Build 20261112) · PHP 8.3.6 · MariaDB 10.11.14 — PHPUnit 11.5.55, Upgrade, Races;
Moodle 5.2 (public/-Layout) · PostgreSQL — Laufzeitmatrix und Levelgrenze;
Maxima 5.46.0 (GCL 2.6.14); Playwright 1.62.1 (Chromium, Firefox), Jest 29.7, Node 22.
Nichts gepusht oder committet.

---

## Auftrag

„Bitte CI fixen, Nacharbeit voll durchziehen!“ — mit dem Re-Audit vom 15.12.2026 (Basis 2026121500) und
den CI-Rohlogs `logs_134104471004.zip` (Dev-CI) und `logs_134105858027.zip` (E2E Games). N = 15 offene
Issues (#18, #28, #23, #27, #29, #14, #9, #21, #22, #24, #16, #15, #5, #20, #30), Ziel 15, Minimum 10;
#4 und #19 geschlossen. Vor der Arbeit jedes Issue (öffentliche Seite) und den Auftrag gelesen,
Scope bestätigt (`00_scope_bestaetigung.md`).

## Entscheidungen und Begründungen

- **Dev-CI rot.** Einzige Ursache: `tests/playwright/e2e-artifacts/.last-run.json` war in `2d87a383`
  noch versioniert (ZIP-Übernahme löscht nichts). Entscheidung: Lieferung zusätzlich als binärer Patch
  gegen `2d87a383` (Löschungen und Modi enthalten, Selbstprüfung `git apply --index` → Tree), und der
  Stale-Job prüft künftig auch den getrackten Baum (`git ls-files -ci --exclude-standard`). Dabei gefunden:
  `.gitignore` schloss mit `ci/` auch `tests/ci/` aus → `/ci/`.
- **E2E Games rot.** Die editor-on-Zellen liefen ohne Editor (Workflow-Standard „none“). Standard jetzt
  `main`. Der Fehler „Invalid parameter value detected“ in Exit/Mentor war lokal weder mit noch ohne
  Editor reproduzierbar (frische CI-gleiche Installation, Voll-Suite); verworfen: die Meldung
  auszublenden. Stattdessen nennt der Bericht den auslösenden Webservice-Aufruf als Kontext.
- **Checkout-403.** Infrastruktur, nicht Code. Wiederholung nur bei transienten Fehlern (höchstens drei
  Versuche), sofort rot bei allem anderen, ein Fallback-Branch nur bei fehlendem Branch und angekündigt;
  offline selbstgetestet. Verworfen: blinde Retries jedes Fehlers (verdeckt echte Fehler).
- **Artefakte.** Redaktion vor jedem Upload, danach erneuter Scan; Upload nur nach erfolgreicher
  Redaktion. Verworfen: Uploads ganz abschalten (Diagnose ginge verloren).
- **Knotenbudget (#9).** Anspruch eines Alternativen-Knotens = Wert seiner `pick` besten Varianten minus
  bereits Bezahltes je Szene. Verworfen: Zahlung je Variante bis `pick` (Teilpunkte + Variantenwechsel
  hätten doppelt gezahlt) und ein Zähler auf Gruppenebene (verliert sich beim Regruppieren).
  Knotenidentität = Menge der qbe, nicht die Seite.
- **Unbelegte Alteinträge (#22).** Verworfen: die Frage im Slot raten (Vorrunde). Ein Eintrag zählt nur
  mit belegter Frage; Beleg = eigene Versuche des Spielers; Unbelegtes wird aufbewahrt, nicht gelöscht.
- **Read-Modify-Write (#22/#24).** Profilsperre über Lesen–Entscheiden–Schreiben im Submit; im Grant
  zweistufig (erst lesen für die Itemsperre, unter der Profilsperre alles neu entscheiden). Beweis mit
  echten Prozessen und deterministischen Barrieren (`tests/race/`), Gegenprobe auf dem Basisstand.
- **Versteckte Fragen (#5/#15).** Gefundener Produktfehler: Der Editor schreibt beim Prüfen auch
  versteckte, gelöste Quest-Stufen um; Moodles Navigation sendet sie. Entscheidung: Die Engine stellt
  Felder nicht präsentierter Fragen vor dem Senden wieder her. Verworfen: Änderung am Editor
  (fremde Komponente, nicht ungefragt) – als externe Abhängigkeit gemeldet.
- **Späte Verschiebung (#20).** Kopfzeile der RPG wird ab dem ersten Paint ausgeblendet statt bei
  „ready“. Verworfen: Schwelle der Matrix anheben.
- **Editor nach „ready“ (#20).** Der Editor lädt seine Bibliothek außerhalb von Moodles Pending-Tracking;
  bei langsamem Start kam seine Werkzeugleiste erst nach dem Spiel. Entscheidung: der Rahmen wartet auf
  die Editoroberfläche (nur wo der Editor laut seinen Laufzeitdaten aktiv ist) und auf 300 ms ruhige
  Seitenhöhe, höchstens 3 s. Verworfen: Platz für die Leiste reservieren (Höhe hängt von Konfiguration
  und Fensterbreite ab) und eine Änderung am Editor (fremde Komponente). Der Start ist bis zum Heben
  des Rahmens als Pending-Skript angemeldet; sonst handeln Behat & Co. auf der verdeckten Seite.
- **Querscrollen auf Moodle 5.x (#20).** Ursache in Moodles „Zurück“-Leiste (Bootstrap-5-Rinne); auf
  Spielseiten abgeschnitten (`overflow-x: clip`). Verworfen: die Prüfung der Matrix lockern.
- **Echter Zoom (#20).** Chromium-Seitenzoom über eine Test-Extension (`chrome.tabs.setZoom`) und
  Schriftgrößen-Präferenzen in Chromium und Firefox; verworfen: CSS-Zoom und reine Viewport-Emulation.
- **Begleiter (#30, L30a).** Entscheidung serverseitig (`companion_service`), Renderer zeichnet nur.

## Geänderte Dateien

Vollständig: Kommentar-ZIP `04_dateiliste.txt` (A/M/D gegen `2d87a383`). Schwerpunkte:
`classes/external/submit_answer.php`, `classes/local/service/{group_policy,companion_service,
page_group_resolver,profile_service,question_map_service,prerequisite_checker,lifecycle}.php`,
`classes/local/integration/stash_bridge.php`, `classes/task/retry_stash_grant.php`,
`classes/local/testing/race_barrier.php`, `db/upgrade.php`, `db/upgradelib.php`, `amd/src/game_engine.js`,
`amd/src/companions.js`, `mode/rpg/amd/src/game.js`, `styles.css`, Workflows, `.github/git-clone-retry.sh`,
`.github/redact_artifacts.py`, Tests (`tests/unit`, `tests/race`, `tests/ci`, Jest, Playwright).
Entfernt: `tests/playwright/e2e-artifacts/.last-run.json` und vier Platzhalter-Testdateien.
Kein neuer Capability-Eintrag; Webservice-Signaturen unverändert (Rückgabe von `export_profile` um
`companions` ergänzt, optional).

## Läufe am Freeze

Rohlogs mit Kommando, Exit und Dauer im Nachweis-ZIP; Bewertung je Issue in `02_abschlussmatrix.md`.

| Lauf | Ergebnis |
|---|---|
| PHPUnit 4.5/PostgreSQL (`PHPUNIT-pg45-full-1216b`) | **460 Tests, 2308 Assertions, OK, 0 übersprungen** |
| PHPUnit 5.0/MariaDB (`PHPUNIT-maria50-full-1216`) | **460 Tests, 2308 Assertions, OK, 0 übersprungen**; 102 PHPUnit-Deprecations (Doc-Kommentar-Metadaten, wegen PHPUnit 9.6/Moodle 4.5 belassen) |
| Behat (`BEHAT-all-1216`) | **37/37 Szenarien, 447/447 Schritte** |
| Jest (`JEST-all-1216`) | **113/113**, 6 Suites |
| Qualitätsgate (`GATE-*`, CI-Toolchain) | phplint, Codechecker 0 Warnungen, PHPDoc, phpcpd, phpmd, validate, savepoints, mustache, Grunt Root + 3 Modi 0 Warnungen, Neubau = Baum, actionlint, Node-/Python-/Shell-Syntax, npm audit 0 high |
| CI-Helfer, Stale (`CI-18-tools-selftest`, `STALE-18-tracked-tree`) | 18/18; Freeze sauber, 2d87a383 rot (Gegenprobe) |
| Races (`RACE-22-24-09-pg45`, `RACE-22-24-09-maria50`) | je 8 Szenarien, 0 Fehler; Gegenprobe auf 2d87a383 rot in 5 Szenarien |
| Upgrade 2026121500 → 2026121600 (`UPG-22-121500-to-121600`) | MariaDB-Kopie: 26 geraten → 26 durch Versuche bestätigt; PG-Kopie der CI-gleichen Site: 12 zugeordnet; zweiter Lauf no-op; Schema ok |
| Neue Browserfälle (`PW-1216-rest-chromium`, `PW-1216-rest-firefox`) | 16/16 (inkl. echter Zoom) und 13/13 |
| Laufzeitmatrix (`PW-1216-matrix-chromium`, `-firefox`, `-moodle52`) | 18/18, 18/18, Moodle 5.2 18/18 + Levelgrenze 3/3 |
| E2E-Games-Workflow, frische CI-gleiche Site mit Editor (`E2E-1216-ci-full`) | **64 bestanden, 1 übersprungen, 0 Fehler**, inkl. Voll-Journeys RPG/Exit/Mentor. Übersprungen: „slow mode script“ – mit `cachejs` ist das Modus-Skript mit der Engine gebündelt und kann nicht verspätet kommen (Fall nicht herstellbar, kein PASS gezählt); der verwandte Fall „start slower than the CSS fallback“ lief grün |
| Collaboration-Suite wie im Workflow (`PW-1216-collab-ci`, `-repeat`) | 9/9 und 9/9, 2 Worker, ohne Retries |

## At-most-once unter echter Nebenläufigkeit

Ja, erneut geprüft: `tests/race/race_runner.php` startet je Szenario unabhängige PHP-Prozesse, die sich
an festen Punkten (`race_barrier`) treffen – Submit/Submit, Submit/Ledger-Retry, Submit/Reset,
Grant/Reset, Grant/Fragenersatz, Grant/Privacy-Löschung, zwei Szenen mit demselben Item, zwei Varianten
eines Knotens; PostgreSQL und MariaDB. Gegenprobe auf `2d87a383` scheitert in fünf Szenarien.

## Offen, Blocker und Grenzen

- **#30:** v4-Artwork und finales Video fehlen (L30b/L30c).
- **#5:** historische Korrelation nur synthetisch reproduziert; Entscheidung zu AK-E13/E01 bei Ralf.
- **Editor (extern):** `local_stackmatheditor` serialisiert eine re-initialisierte Eingabe
  verlustbehaftet (`2* x` → `2x`).
- **block_stash 1.3.2 `maxnumber`:** externer Blocker des Stash-Userdaten-Restores (#14/#29).
- **CI:** Läufe am abschließenden Commit muss der Auftraggeber auslösen.

## Nicht gepusht

Nichts wurde committet oder gepusht. Freeze = Tree-Hash des Arbeitsbaums (`03_freeze.md`); Übernahme
per Patch (`git apply --index`) ergibt exakt diesen Tree.

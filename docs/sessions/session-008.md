# Session 008 — Re-Audit 14.12.2026 auf `d909bd54` (#1, #3–#5, #7–#9, #13–#16, #18–#30)

**Status:** abgeschlossen (Ergebnisse unten; offene Punkte und Blocker am Ende)
**Version:** 2026090258 (Release bleibt 0.9.0)
**Ausgangsstand:** `develop` bei `d909bd54ed388f6f5c94bc0a65dc0864275c2962` (= 2026090257); der Auftrag
vom 14.12. ersetzt den Auftrag auf `d19a32e` vollständig.
**Konstellationen der Läufe:**
Moodle 4.5.17 (Build 20261207) · PHP 8.3.6 · PostgreSQL 16.15 — Entwicklungssite, PHPUnit, Behat, Playwright, k6;
Moodle 5.0.12 (Build 20261112) · PHP 8.3.6 · MariaDB 10.11.14 — PHPUnit, Upgrade-Pfade, Browserlauf;
qtype_stack 2026111800 mit Maxima 5.46.0, qbehaviour_stackmathgame 2026090229, local_stackmatheditor 2026100800,
block_stash 2019112800 (1.3.2); Playwright 1.62.1 (Chromium 1234, Firefox 1538), chromedriver 151, k6 0.54.0,
Jest 29.7, Node 22. Nichts wurde gepusht oder committet (lokaler Zweig `work`, Freeze als Tree-Hash).

---

## Auftrag

„Weitermachen, CI fixen, nacharbeiten.“ — mit dem Re-Audit-Auftrag vom 14.12.2026 und den CI-Rohlogs
`logs_133575746057.zip` (Dev-CI auf `d909bd54`). N = 24 offene Issues (#2 und #6 geschlossen, nicht
erneut geführt), Gesamtziel 24, Mindestziel 10; #30 ist ein eigener Featureumfang.

## Entscheidungen und Begründungen

- **Mehrteilige STACK-Fragen (gefunden durch das neue k6-Orakel).** Die Belohnung hing an der letzten
  bewerteten Teilantwort: Ein richtiger Teil von vier galt als gelöst. Jetzt zählt die gewichtete Summe
  der jeweils letzten Teilbewertung (`get_parts_and_weights()`); verworfen wurde, die Gesamtnote des
  Versuchs zu verwenden, weil sie bei „deferred feedback“ während des Versuchs nicht existiert.
  Teilpunkte zuerst, volle Punktzahl später zahlt die Differenz (einmal insgesamt).
  Folge in den Tests: Vier Behat-Szenarien (`branch_navigation`, `page_groups`) beantworteten von
  STACKs „test3“ nur den ersten von vier Teilen und erwarteten trotzdem den Weg weiter — sie hatten
  den Fehler mitgetestet. Sie beantworten jetzt alle Teile (neuer Schritt „I answer every part of the
  presented question correctly“); die Falsch-Pfade bleiben unverändert.
- **Spielbar statt nur eingeschaltet (#21).** Alle schreibenden und zahlenden Pfade verlangen
  `quiz_configurator::is_running()` (eingeschaltet *und* ohne Blocker). Eine eingeschaltete, aber
  unspielbare Aktivität legt weder Profil noch Karte an. Folge: die PHPUnit-Fixture hat jetzt eine echte
  STACK-Frage (test3), Tests ohne CAS werden übersprungen statt grün zu melden.
- **Keine Rekonstruktion bei der Migration (#22).** Ein „guessed“ zugeordneter Eintrag wird aus dem
  aktiven Fortschritt genommen, aber nicht gelöscht (`legacyslots`, Protokoll in
  `progressjson.migrations`); Punkte/XP bleiben, Szenen werden nachgespielt. Abgelehnt: eine Heuristik
  über Versuchsdaten, weil sie die gleiche unbelegte Annahme nur verschiebt.
- **Fachliche Szenenidentität (#22).** Ein Solve merkt sich den Fragebankeintrag (`qbe`); nach Umordnung
  oder Ersatz beginnt der Slot neu. Abgelehnt: Identität über die Frage-ID (ändert sich mit jeder
  Version und würde jede Korrektur der Lehrkraft als neue Szene werten).
- **Stash-Vergabe mit Schuldbuch (#24).** Die Vergabe und ihr Ledger-Eintrag entstehen in einer
  Transaktion unter einer Sperre je Szene; scheitert sie, wird sie als offen vermerkt und vom Ad-hoc-Task
  `retry_stash_grant` (5 Versuche, 5 min Abstand) nachgeholt. Ein fremdes/gelöschtes Item wird
  abgelehnt — kein lokaler Ersatz, weil ein stiller Ersatz eine Belohnung erfindet, die die Lehrkraft
  nicht konfiguriert hat.
- **Read/Write-Grenze (#27).** Lesepfade berechnen die Fragekarte (`question_map_service::view()`),
  geschrieben wird nur bei expliziter Synchronisation, beim Speichern einer Karte, bei
  Quizstruktur-Ereignissen und beim Submit.
- **Erster Paint bei langsamem Start (#20).** Die CSS-Notfreigabe nach 8 s blieb (falls nie ein
  Engine-Skript läuft). Neu: sobald die Engine läuft, übernimmt sie den Rahmen (`smg-game-booting`,
  stoppt die CSS-Freigabe) mit eigenem Limit von 30 s; danach gibt sie einmalig an die Standardansicht
  ab, und ein später eintreffender Modus übernimmt die Seite nicht mehr. Abgelehnt: die CSS-Frist
  einfach zu verlängern — Nutzer ohne funktionierendes Skript würden länger auf eine leere Fläche sehen.
- **#30 ohne erfundene Kunst.** Struktur, Validierung, Darstellung und Tests sind umgesetzt; die
  beauftragten v4-Grafiken (2172×724, fünf Welten, Maschinen, Held) liegen nicht vor. Ein synthetisches
  Platzhalterdesign (`tests/fixtures/designs/rpg_industry`, erzeugt von `build_rpg_industry.py`) trägt die
  Struktur und ist klar als Platzhalter gekennzeichnet.

## Ergebnis je Issue (Kurzfassung; Details im Kommentar-ZIP)

| Issue | Umsetzung | Beleg |
|---|---|---|
| #18 | Registry gelöscht (`git rm`), PHPCS/ESLint/Gherkin korrigiert, Audit high/critical behoben, Discovery geprüft | Gates, `--list` beider Configs, Stale-Check |
| #28 | Lockfile (`cross-spawn` 7.1.2, `ws` 8.23.2), 0 high/critical; verbleibend 18 moderate nur im Jest-Dev-Baum | `npm audit`, Jest 102/102 |
| #21 | `''`/`[]` abgewiesen, kumulative Grenze (32 Einträge/4 KB) unter Lock, Running-Guard auf allen Schreib-/Prefetch-Pfaden, Shortcodes ohne Profilanlage | `progress_endpoint_security_test`, `runtime_endpoints_security_test` |
| #22 | Migration ohne Raten + Rücknahme, RMW unter Lock, Erstprofil-Race, `qbe`-Identität | `progress_migration_test`, `progress_scope_test`, Race-Skript (alt: 196/500 verloren, 11/12 Fehler; neu: 0) |
| #24 | Ledger + Retry-Task, Sperre je Item, Fremditem abgelehnt | `stash_bridge_test` |
| #19 | Orakel nur endliche Ganzzahlen, QE-Bewertung je Knoten, frische Fixture | Jest `race_oracle`, k6 +10/+60, 8 Negativläufe Exit 107 |
| #7 | HUD je Quiz, gemeinsame Kampagnenpunkte | Playwright `hud-state` (2), Jest `rpg_hud_cache` |
| #9 | Strukturfehler erster Level, Levelname am Pfeil, Gruppen-/Levelanzeige | `flow_service_test`, `page_group_resolver_test`, Playwright `quest-through`, `alternatives` |
| #1 | Seitenzählung der Übersicht (0→1, gefunden bei der UX-Prüfung), Rebuild-Behat | Behat `flow_editor.feature`, Playwright `flow-overview` (10/30 × Desktop/schmal) |
| #27 | `view()` ohne Schreiben, Struktur-Ereignisse | `query_budget_test`, `measure.php` |
| #29 | Restore/Duplicate 5.x, Upgrade-Pfade PG+MariaDB mit Abbruch/Wiederanlauf | `lifecycle_test`, Upgrade-Ketten (s. u.) |
| #23 | – (Rohbelege auf zwei DBs) | `privacy_full_test` auf PG und MariaDB |
| #8 | Rücknahme protokolliert und in den Einstellungen angezeigt | `label_rights_test` |
| #13/#14 | – (Nachweis 4.5/5.0/5.2) | Playwright `menu-check` und `game-settings-ui` auf 4.5/PG, 5.0/MariaDB, 5.2/PG (eigens aufgesetzt) |
| #3 | Abschalt-Szenario im Browser | Behat `game_activation.feature` |
| #4 | – | Playwright `design-switch` |
| #5 | Mehrfeldfrage als Fixture | Playwright `multi-field` (Editor aus/an/abwesend, Firefox), `answer-matrix` |
| #15/#16 | – (Matrix) | `runtime-matrix` (4.5/5.0/5.2, Firefox), `rpg-verified-play` Firefox Editor aus; **offen:** Firefox + Editor an + Äquivalenzkette |
| #20 | Boot-Übernahme des Rahmens | Playwright `early-frame` (5), `runtime-matrix`, Vorher/Nachher-Filmstreifen |
| #25 | Lesen als begrenzter Stream, Encounter-Roundtrip | `package_read_limits_test`, `encounter_schema_test` |
| #26 | Labelbindung an den Kurs, Grouping der Aktivität | `leaderboard_scope_test` (12, inkl. echtem Filter) |
| #30 | Encounters deklarativ, Validator, RPG-Darstellung, Begleiter | `encounter_schema_test` (17), Jest `companions`/`rpg_encounters`, Playwright `companions` |

## Läufe (am Freeze; vollständige Matrix mit Kommando, Exit, Dauer und Rohlog im Nachweis-ZIP)

| Lauf | Ergebnis |
|---|---|
| PHPUnit 4.5/PostgreSQL (`PHPUNIT-pg45-full-r3`) | **426 Tests, 1980 Assertions, OK**, 14 übersprungen (4 Platzhalter, 10 für abwesende optionale Integrationen) |
| PHPUnit 5.0/MariaDB (`PHPUNIT-maria50-full-r3`) | **426 Tests, 1980 Assertions, OK**, 14 übersprungen; ohne STACK Math Editor (wie CI) |
| Jest (`JEST-all`) | **102/102**, 6 Suites |
| Qualitätsgate (`GATE-*`) | phplint, Codechecker (0 Warnungen), PHPDoc, phpcpd, phpmd, validate, savepoints, mustache (vnu lokal), Grunt Root + 3 Modi (0 Warnungen), Builds = Repository, actionlint, Node-Syntax, npm audit Jest/Playwright: 0 high/critical |
| Behat (`BEHAT-all`, Chrome + BrowserKit) | **37/37 Szenarien, 447/447 Schritte** |
| Playwright Chromium 4.5 | Rest-Suite 20/20, Volljourneys RPG/Exit/Mentor 3/3, HUD 2/2, Early Frame 5/5, Laufzeitmatrix 7/7, Menü 6/6, Mehrfeld 2/2, Begleiter 1/1, Flow-Übersicht 4/4 |
| Playwright Firefox 4.5 | Matrix 7/7, Antwortmatrix 4/4, Early Frame 5/5, Mehrfeld 2/2, Editor-aus-Journey 1/1; **offen:** Editor an + Äquivalenzkette (s. u.) |
| Playwright Moodle 5.0/MariaDB | Einstellungen 7/7, Menü 6/6, Editor abwesend 10/10 (5 bewusst übersprungen: Editor-an-Fälle, gebündeltes JS), Matrix 9/9 |
| Playwright Moodle 5.2/PostgreSQL | Einstellungen 7/7, Menü 6/6, Early Frame 4/4 (+1 ausgewiesen übersprungen), Antwortmatrix 4/4, Matrix 7/7 (Editor an, 390 px und 200 %) |
| Filmstreifen #20 | vorher (`d19a32e`) 179–207 Frames mit nativer Frage je Dokument, nachher 0 in allen sechs Dokumenten |
| Upgrade-Pfade #29 | PG und MariaDB: 52→57→58, 52→58, 57→58 abgebrochen + fortgesetzt, Wiederholung idempotent; Ergebnis je Spieler identisch über beide DBs und alle Wege; Schema/Indizes = Fresh, `check_database_schema` ok |
| Race/k6 | +10 (1 Knoten) und +60 (6 Knoten, 6/6 voll), 8 Negativläufe Exit 107; `profile_race` neu 0 Verluste (alt 196/500 verloren, 11/12 Erstprofil-Fehler) |
| Messung #27 | `L27-measure` (15 Wiederholungen): Kartenlesen 300 Slots kalt 6,6 ms / 6 Reads / 0 Writes; Sync unverändert 0 Writes; Submit Plugin-Reads konstant 79 (Zeit wächst mit Core-Attempt-Laden); Galerie 1000 Designs 0,7 ms / 2 Reads; Privacy-Export 10 000 Ereignisse/300 Szenen 1,46 s, 22 MB Spitze |

## At-most-once-Garantie unter echter Parallelität

Erneut geprüft: k6 mit 30 VUs auf derselben Szene (+10 XP genau einmal) und auf sechs Szenen (+60),
Gegenproben mit falscher/teilweiser Antwort (Abbruch, Exit 107); `profile_race.php` mit 12 parallelen
Prozessen für Erstprofil, Reset gegen Submit und Mehrknoten-Schreibvorgänge; Stash-Ledger unter Sperre
(`stash_bridge_test`).

## Offen, Blocker und Grenzen

- **Firefox + STACK Math Editor, Äquivalenzkette (#15/#16):** Nach dem Check einer Kette (Textarea mit
  Editorzeilen) sind die Editorzeilen in Firefox weg; die native Textarea bleibt stehen, die Engine lädt
  nicht neu und meldet nichts. In Chromium (4.5/5.0/5.2) und für einzeilige Eingaben in Firefox
  (Mehrfeldfrage, Editor an) tritt das nicht auf. Belegt durch Video und Kontaktbogen
  (Traces `15_firefox_editor_equiv_finding`). Nächster Schritt: eingrenzen, ob das Textarea-Modul des
  Editors in Firefox ersetzte Inhalte nicht beobachtet (stackmatheditor#100) oder `watchForSurface()` die
  ersetzte Frage nicht mehr als aktuelle erkennt.
- **#30 Artwork:** Die beauftragten v4-Grafiken liegen nicht vor; das Platzhalterdesign trägt nur die
  Struktur. Das Abnahmevideo D03/D07 ist ohne die Grafiken nicht sinnvoll.
- **block_stash 1.3.2 (2019112800):** Der eigene Restore des Blocks scheitert unabhängig von diesem Plugin
  (`blocks/stash/classes/persistent.php:134`, „Unexpected property 'maxnumber'“), isoliert reproduziert.
- **Historische Frage 3 (#5):** nicht korrelierbar (Altartefakte nicht verfügbar); gleichwertige
  synthetische Reproduktion: eine ungültige Eingabe wird nicht bewertet und zahlt nichts.
- **Classic-Theme:** nicht geprüft (nicht Teil der Originalverträge).
- **Moodle 5.0 mit gebündeltem JavaScript:** Der Fall „Modusskript kommt später als die Engine“ kann
  dort nicht auftreten (beide im selben Bündel) und wird ausgewiesen übersprungen; der langsame Start
  ist dort über die verzögerte Serverantwort geprüft.

## Nicht gepusht

Nichts wurde committet oder gepusht. Der Freeze ist der Tree-Hash des Arbeitsbaums (Kommentar-ZIP,
`03_freeze.md`); `classes/game/mechanic_registry.php` ist im Arbeitsbaum gelöscht und bei der Übernahme
mit `git rm` nachzuziehen.

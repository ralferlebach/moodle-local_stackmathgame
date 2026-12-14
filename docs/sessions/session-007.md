# Session 007 — Folgeaudit 02.11. und Re-Audit 03.11.2026 (#1–#29)

**Status:** abgeschlossen (Ergebnisse unten; offene Punkte am Ende)
**Version:** 2026090257 (Release bleibt 0.9.0; 2026090253–56 nur Zwischenstände dieser Sitzung)
**Ausgangsstand:** `develop` bei `d19a32e` (= 2026090252)
**Konstellation der Läufe:** Moodle 4.5.15+ (Build 20261030), PHP 8.3.6, PostgreSQL 16.15,
qtype_stack mit Maxima, block_stash und block_xp installiert, local_stackmatheditor installiert,
Chromium (Playwright 1.62.1), k6 0.54.0. Kein MariaDB-, Firefox- oder Moodle-5.x-Browserlauf.

---

## Auftrag

1. CI fixen (stale files), dann alle Issues vollumfänglich abarbeiten, einschließlich der offenen
   und nicht abgehakten Restarbeiten (Folgeaudit G01–G10).
2. Zusätzlich der Re-Audit-Auftrag vom 03.11.2026: #20, #21–#29 und die zurückgenommenen Haken
   in #5/#7/#9.

## Ergebnis je Issue

| Issue | Was sich geändert hat | Nachweis |
|---|---|---|
| #18 stale files | `rpg-full-ui.spec.js`, `support/auth.js` entfernt; dazu jetzt der Legacy-AMD-Zweig und `mechanic_registry.php` (in `db/removed_files.txt`) | `static_checks_test` prüft, dass erklärt entfernte Dateien fehlen; **im Repo per `git rm` nachziehen, s. u.** |
| #21 Progress-APIs | Deltas ≠ 0 abgewiesen, nur Client-Ereignistypen, strikte JSON-Prüfung, Ablage unter `client`; Spiel aus → Schreibpfade abgewiesen, Lesepfade erzeugen nichts | `progress_endpoint_security_test` (9), `api_helper_test`, `stack_submit_test` (echter STACK-Submit positiv) |
| #22 Knotenidentität | `activities.<cmid>.slots`, Profil-Sperre für alle Schreibpfade, Migration mit Protokoll, HUD-Cache pro Quiz | `progress_scope_test`, `progress_migration_test`, Jest `rpg_hud_cache`; **k6: 6 Szenen parallel, 30 VUs → 60 XP, 6/6 gelöst** |
| #23 Privacy | vollständiger Export, Log-only-Nutzer, abhängige Zeilen, Autorenschaft, Aufbewahrungs-Task | `privacy_full_test` (7, feldweise) |
| #24 Bridges | nur `firstsolve`; Stash-Item muss zum Kurs-Stash gehören (Speichern und Vergabe) | `bridge_firstsolve_test` (Produktionspfad submit → Dispatcher → block_stash), angepasste Bridge-Tests |
| #25 Designpakete | Export mit Artwork/Thumbnail/Sprites, Ersatz in einer Transaktion mit Referenz auf alte Dateien, Grenzen vor dem Entpacken, CRC-Prüfung, lokalisierte Meldungen | `design_roundtrip_test` (Byte-Vergleich neu und Ersatz, injizierter Lesefehler, Limit+1) |
| #26 Leaderboard | Capability, Kurs-/Gruppenscope, Kampagnenscope nur per Site-Einstellung | `leaderboard_scope_test` (7) |
| #27 Performance | Ein-Zeilen-Lookup, Sync einmal pro Request, Seitenlayout in einer Abfrage, Galerie paginiert, POST für Sync/Bulk | `query_budget_test`: Submit 10 Slots 66 Reads / 9 Writes, 30 Slots 60 / 9; Karten-Lookups konstant, 0 Writes |
| #28 Qualität | Legacy-AMD entfernt, Kommentare als Invarianten, Strings lokalisiert, Jest-Lockfile + `npm ci` + Audit-Gate | `static_checks_test`; Jest-Audit: 0 high/critical, 4 low + 16 moderate (nur Dev-Werkzeug Jest 29.7/jsdom 20; einziger „Fix“ wäre Jest 25) |
| #29 Lebenszyklus | Backup/Restore/Duplicate, Löschen von Aktivität/Kurs, Reset | `lifecycle_test` (6, echte Backup-/Restore-Controller); Schema-Check der aktualisierten Site: „Database structure is ok“ (nur PostgreSQL) |
| #20 Erster Paint | serverseitiger Body-Zustand + `styles.css`, Engine hebt auf (ready/failed), CSS-Notausgang nach 8 s | Jest (4), Playwright `early-frame` (4): kein natives `.que` vor ready bei Erstaufruf/Reload/langsamem Modusskript; Ausfall → Standardansicht; ohne JS → Quiz sofort |
| #1 Rebuild | Karten folgen ihrer Frage (Fragebank-Eintrag), Sprungziele wandern mit | `cards_follow_questions_test`, Behat `flow_editor.feature` (Rundreise) |
| #2 complete | Vorrang Note → complete | `outcome_complete_test`, Playwright `outcome-complete` |
| #3 Aktivierung | – | Behat `game_activation.feature` (positiv über die Oberfläche, und Abschalten) |
| #4 Assets | – | Playwright `design-switch`: RPG → Exit → Mentor → RPG-Design ohne optionale Assets, je kein 4xx, kein kaputtes Bild |
| #5/#15/#16 Antwortkette | – | Playwright `answer-matrix` (ungültige Eingabe, Speicherfehler mit Erholung, Doppelklick, 200 %-Zoom) zusätzlich zu `rpg-verified-play` |
| #6, #8, #14 | gemeinsamer Guard; Rechte-Matrix + Upgrade; Designsuche/„kein Design“ | Unit-Tests; Playwright `game-settings-ui` (7) |
| #7/#19 HUD und Race | Orakel scheitert bei 0, Übervergabe, unlesbar, ungültig; Mehrszenenmodus | Jest `race_oracle` (5), k6 positiv **und negativ (Exit 107)**, Playwright `hud-state` |
| #9 Quest | – | Playwright `quest-through`: Stufe 1→2 (Reload)→3, dann Folgeszene Seite 2 |
| #13 Menü | – | `docs/MENU_MATRIX.md` (4.5 verifiziert, 5.x/Classic ausdrücklich nicht) |

## Läufe (tatsächlich ausgeführt, am Endstand)

| Lauf | Ergebnis |
|---|---|
| PHPUnit `local_stackmathgame_testsuite` | **378 Tests, 1696 Assertions, OK, 14 übersprungen** (4 Platzhalter, 10 für abwesende optionale Integrationen) |
| Jest | **64/64**, 4 Suites |
| Codechecker (`--max-warnings 0`), PHPDoc, Savepoints, Mustache, Grunt/ESLint | grün; AMD-Builds entsprechen den Quellen (neu gebaut und verglichen) |
| Behat ohne JavaScript (`@local_stackmathgame&&~@javascript`) | **15/15 Szenarien, 180/180 Schritte** |
| Behat mit JavaScript | lokal nicht ausführbar (chromedriver ≠ Chrome); läuft in der CI |
| Playwright e2e (ohne die drei Voll-Journeys) | **23/23 im ersten Versuch** |
| Playwright Voll-Journeys RPG / Exit / Mentor | **3/3** (RPG im ersten Lauf; Exit und Mentor scheiterten zunächst, weil die vielen Testdesigns der Settings-Spec ihr Design hinter Platz 50 schoben und der Journey-Helfer nicht suchte - Helfer sucht jetzt wie eine Lehrkraft; danach 2/2) |
| Playwright Collaboration-Suite (`playwright.config.js`) | **6/6** nach Behebung eines echten Kontrastfehlers (Platzhalter „No preview“ 4,42:1 < 4,5:1, nur sichtbar bei Designs ohne Vorschaubild) |
| k6 Race | gleiche Szene 30 VUs: genau +10 XP; Gegenprobe falsche Antwort: Abbruch `no-award`; 6 Szenen: +60 XP, 6/6 |

## Bitte im Repository nachziehen

Ein ZIP kann keine Dateien löschen; der `stale-files`-Job bricht sonst ab:

```bash
git rm tests/playwright/e2e/rpg-full-ui.spec.js tests/playwright/e2e/support/auth.js \
  classes/game/mechanic_registry.php \
  amd/src/{bootstrap,app,api_client,navigation_controller,state_store,event_bus,ui_renderer,question_controller}.js \
  amd/build/{bootstrap,app,api_client,navigation_controller,state_store,event_bus,ui_renderer,question_controller}.min.js \
  amd/build/{bootstrap,app,api_client,navigation_controller,state_store,event_bus,ui_renderer,question_controller}.min.js.map
```

`tests/jest/package-lock.json` ist jetzt eingecheckt (die Zeile in `.gitignore` ist entfernt).

## Offen bzw. nicht nachgewiesen

- **MariaDB, Moodle 5.0/5.2 im Browser, Firefox, NVDA, Classic-Theme:** hier nicht ausgeführt.
  Upgrade-vs-Fresh nur auf PostgreSQL mit dem in dieser Sitzung aktualisierten Stand geprüft.
- **Editor „nicht installiert“** (#16): lokal nicht herstellbar ohne Deinstallation; „installiert,
  aus“ und „an“ sind abgedeckt.
- **Teilpunkte (#5):** die Fixtures haben keine Frage mit Teilpunkten; die Regel ist per
  PHPUnit abgedeckt, nicht im Browser.
- **#20 Szenenkomposition:** der frühe Rahmen verhindert die native Zwischenansicht; ob Frage,
  Toolbar und Feedback das Levelbild in allen Modi bei allen Breiten nie verdrängen, ist nicht
  vollständig visuell abgenommen.
- **block_stash-Restore:** der Restore des installierten block_stash scheitert unabhängig von
  diesem Plugin („Unexpected property 'maxnumber'“). Ohne mitgesicherten Stash entfernt die
  Wiederherstellung die Stash-Belohnung aus der Regiekarte (getestet); mit Stash ist sie hier
  nicht prüfbar.
- **Fortschritt bei umgeordneten Quizzen:** Karten folgen ihrer Frage; gespeicherter Fortschritt
  bleibt an der Slotposition (Versuche behalten ihr eigenes Layout).

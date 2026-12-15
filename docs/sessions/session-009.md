# Session 009 — Re-Audit 15.12.2026 auf `8d69cf65` (#4, #5, #9, #14–#16, #18–#24, #27–#30)

**Status:** abgeschlossen (Ergebnisse unten; offene Punkte und Blocker am Ende)
**Version:** 2026121500 (Release bleibt 0.9.0; Versionsnummer auf Wunsch tagesaktuell)
**Ausgangsstand:** `develop` bei `8d69cf65` (= 2026090258, Tree `034b4eeb`).
**Konstellationen der Läufe:**
Moodle 4.5.17 (Build 20261207) · PHP 8.3.6 · PostgreSQL 16.15 — Entwicklungssite, PHPUnit, Behat, Playwright, k6;
CI-gleiche Site: frischer `MOODLE_405_STABLE`-Klon (Head 6c9700dc, 4.5.17+ Build 20261215), `npm ci` nach Moodles
Shrinkwrap, Geschwister aus frischen Upstream-Klonen (qtype_stack e8f0e2ec, adaptivemultipart d4c26cfc,
qbehaviour_stackmathgame e2de12de, filter_shortcodes f46404d8, qbank_importasversion 16018626, block_xp e7acd172,
block_stash 6b463b57), PHP-Builtin-Server mit 8 Workern, 2 Playwright-Worker;
Moodle 5.0.12 (Build 20261112) · PHP 8.3.6 · MariaDB 10.11.14 — PHPUnit (PHPUnit 11.5.55), Upgrade;
Maxima 5.46.0 (GCL 2.6.14; Ubuntu 24.04) sowie zur Diagnose Maxima 5.49.0 (GCL 2.7.1; Ubuntu 26.04-Paket);
Playwright 1.62.1 (Chromium, Firefox), k6 0.54.0, Jest 29.7, Node 22. Nichts gepusht oder committet.

---

## Auftrag

„Bitte Playwright und CI fixen! Dann Nacharbeit. Und bitte Versionsnummer tagesaktuell.“ — mit dem
konsolidierten Re-Audit vom 15.12.2026 und den CI-Rohlogs `logs_133875113208.zip` (Collaboration-
Playwright), `logs_133874452226.zip` (Dev-CI) und `playwright-failures.zip`. N = 17 offene Issues,
Ziel 17, Minimum 10.

## Entscheidungen und Begründungen

- **Grunt „stale“ (CI).** Ursache war nicht der Quellcode, sondern die Toolchain: `npm install` statt
  `npm ci` löst neuere Babel-/Terser-Stände auf als Moodles Shrinkwrap; Bytes von `.min.js` und `.map`
  unterscheiden sich. Gebaut wird jetzt ausschließlich mit der CI-Toolchain (frischer Moodle-Klon,
  `npm ci`); zwei saubere Neubauten sind byte-identisch. Verworfen: Ignorierlisten oder ein Lockern der
  CI-Prüfung.
- **Collaboration-Playwright hing.** Nicht der Test war falsch, sondern das Runner-Image: Ubuntu 26.04
  liefert Maxima 5.49 auf GCL 2.7.1; STACKs CAS-Aufruf aus Moodle rechnet dort endlos. Lokal mit
  derselben `.deb` exakt reproduziert, mit dem Maxima von Ubuntu 24.04 grün. Entscheidung: Runner pinnen
  (`ubuntu-24.04`, wie die moodle-plugin-ci-Jobs) und einen Maxima-Wächter vorschalten, der einen
  GCL-2.7-Build sofort ablehnt. Verworfen: Timeouts verlängern (der Prozess endet nie) und
  Maxima selbst bauen (nicht Aufgabe dieses Plugins; STACKs eigener Healthcheck erkennt den Fall nicht).
  Der Starthelfer wartet nun auf das Ergebnis statt auf eine Momentaufnahme und nennt bei Ausbleiben
  die offene Anfrage. Die Anmeldung erkennt eine von Moodle zurückgewiesene erste Anmeldung nach einer
  Cache-Leerung (`POST 303 → /login/index.php?loginredirect=1`, im Serverlog belegt) und füllt das
  Formular genau einmal erneut aus; eine zweite Zurückweisung ist ein Fehler.
- **Knotenidentität (#22).** Identität = Frage (qbe), Slot = Ort. Verworfen: Fortschritt nach Slot
  verwerfen, sobald sich die Frage im Slot ändert (so bisher) — das löschte den Fortschritt einer nur
  verschobenen Frage und ließ sie erneut zahlen. Ein Alt-Eintrag ohne qbe gehört der Frage, die jetzt im
  Slot steht; der Upgradeschritt schreibt genau diese Zuordnung in die Daten.
- **Alternativen (#9).** Eine Alternativenseite ist ein Knoten mit dem Budget `pick` über alle Versuche;
  sie verzweigt nach der Karte des Knotens. Verworfen: Belohnung je Versuch (Wiederholen bis zur
  Lieblingsfrage wäre bezahlt worden).
- **Stash-Grant (#24).** Sperren in fester Reihenfolge Grant → Item → Profil, alle bis nach dem Commit;
  vor jeder Auszahlung erneute Prüfung der Szene. Ein deaktivierter Block schaltet die Integration ab —
  damit ist der Inventar-Fallback in beiden CI-Suiten ohne Skip testbar.
- **Privacy-Export (#27).** In Teilen zu 500 Ereignissen; Spitzenspeicher bleibt konstant.
- **Laufzeitmatrix (#20).** Echter Browserzoom (Viewport/Gerätepixelverhältnis) statt CSS-Zoom, alle
  18 Zellen standardmäßig, harte Assertions. Zwei dabei gefundene Kompositionsfehler behoben: In der RPG
  scrollt die Frage innerhalb des Pergaments, statt die Bühne aus dem ersten Bildschirm zu schieben; im
  Mentor-Modus bleibt der Tutor am unteren Fensterrand sichtbar, während eine lange Frage scrollt.
- **Firefox + Editor + Äquivalenzkette (#15/#16).** Ursache gefunden und behoben (Grenze Engine ↔ SME
  #100): Der Editor (SME) initialisiert ersetzte Fragen nicht neu (bekannt, stackmatheditor#100); dafür
  hat die Engine ein Sicherheitsnetz (`watchForSurface`: Neuladen, wenn nichts verloren geht). Dieses
  Netz entschied zu früh: noch während der Prüfung, wenn der alte, vom Editor bearbeitete Frageteil noch
  im Panel steht, galt die Eingabefläche als „vorhanden“ und das Netz beendete sich. Firefox kam
  schneller an diese Stelle als Chromium. Jetzt entscheidet das Netz erst nach der Prüfung. Keine
  Änderung an fremden Komponenten.

## Ergebnis je Issue

Siehe Kommentar-ZIP (`01_umsetzung_je_issue.md`, `02_abschlussmatrix.md`).

## Läufe am Freeze (Rohlogs mit Kommando, Exit, Dauer im Nachweis-ZIP)

| Lauf | Ergebnis |
|---|---|
| PHPUnit 4.5/PostgreSQL (`PHPUNIT-pg45-full`) | **440 Tests, 2112 Assertions, OK**, 14 übersprungen (4 Platzhalter, 10 für abwesende optionale Integrationen) |
| PHPUnit 5.0/MariaDB (`PHPUNIT-maria50-full`) | **440 Tests, 2112 Assertions, OK**, 14 übersprungen; 101 PHPUnit-Deprecations (alle Doc-Kommentar-Metadaten) |
| Behat (`BEHAT-all`) | **37/37 Szenarien, 447/447 Schritte** |
| Jest (`JEST-all`) | **102/102**, 6 Suites |
| Qualitätsgate (`GATE-*`, CI-Toolchain) | phplint, Codechecker 0 Warnungen, PHPDoc, phpcpd, phpmd, validate, savepoints, mustache, Grunt Root + 3 Modi 0 Warnungen, Neubau = Baum (JS + Maps), actionlint, Node-Syntax, npm audit 0 high/critical |
| Collaboration-Playwright, CI-gleiche Site (`PW-18-04-14-collab-ci-firstpass`, `PW-18-collab-ci-firstpass-repeat`) | 9/9 first-pass, zweimal hintereinander, je nach Cache-Leerung, 2 Worker, ohne Retries |
| Laufzeitmatrix (`PW-20-runtime-matrix-*-full`) | Chromium 18/18, Firefox 18/18 |
| Firefox Editor an (`PW-15-*`, `PW-16-*`) | Verifizierte RPG-Journey 4/4, Mehrfeld + Antwortmatrix 6/6 |
| E2E regulär Chromium (`PW-e2e-regular-chromium`, `PW-e2e-game-full-ui-chromium`) | 29/29 + Voll-Journeys RPG/Exit/Mentor über die Oberfläche 3/3 (im ersten Lauf ohne geladenen Seed abgebrochen, mit frischem `e2e-seed.php` nachgeholt) |
| k6 (`K6-19-*`) | positiv XP 0 → 10, Exit 0; negativ „Race-Orakel: unreadable“, Exit 107 |
| Upgrade 2026090258 → 2026121500 (`UPG-22-*`) | PG, MariaDB und CI-gleiche Site: Backfill, Wiederholung no-op, Schema ok |
| Messung (`MEAS-27-*`), GET-Wächter (`SEC-27-*`) | Export 162,4 → 2,5 MiB bei 50 000 Ereignissen; GET ändert nichts, POST-Gegenprobe ändert |

## Offen, Blocker und Grenzen

- **#30:** v4-Artwork fehlt weiterhin (Blocker für L30b/L30c); L30a nicht in dieser Runde.
- **#5 historische Frage 3:** nicht korrelierbar (Altartefakte nicht verfügbar).
- **PHPUnit-Deprecations (#28):** alle 101 auf PHPUnit 11.5 sind Metadaten in Doc-Kommentaren
  (58 Klassen, 43 Methoden: `@covers`, `@coversNothing`, `@dataProvider`, `@runInSeparateProcess`).
  Bewusst belassen, solange Moodle 4.5 (PHPUnit 9.6, kennt keine Attribute) unterstützt wird.
- **CI:** Der grüne Lauf auf dem abschließenden Commit muss vom Auftraggeber ausgelöst werden.

## Nicht gepusht

Nichts wurde committet oder gepusht. Der Freeze ist der Tree-Hash des Arbeitsbaums (Kommentar-ZIP,
`03_freeze.md`); `tests/playwright/e2e-artifacts/.last-run.json` ist im Arbeitsbaum gelöscht und bei der
Übernahme mit `git rm` nachzuziehen.

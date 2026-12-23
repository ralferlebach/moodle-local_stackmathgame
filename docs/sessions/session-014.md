# Session 014 — Re-Audit vom 22.12.2026 auf `27390e52`: CI und Restaufgaben A–F

**Status:** abgeschlossen
**Version:** 2026122200
**Ausgangsstand:** `develop` bei `27390e52` (2026122100). Nichts gepusht oder committet; Abgabe als
Patch, Code-ZIP, Kommentar und Nachweise.

---

## Auftrag

Nacharbeitsauftrag `StackMathGame_Reaudit_2026-12-22_2026122100` mit den CI-Logs `137724520321` (Dev:
JS-Job rot durch `npm audit`, parse5) und `137724788808` (Games-Dispatch auf MOODLE_503_STABLE mit PHP 8.2).
Offen: #5, #9, #18, #20, #21, #22, #24, #30 mit 29 Kriterien; Restaufgaben A–G. Externe Blocker
unverändert: #5 (AK-E01, AK-E13, Ursachen-DoD) und #30 (finales v4-Artwork, Provenienz, ein Video).

## Entscheidungen

- **CI parse5:** kein `audit fix --force`, keine Ausnahme. Jest 30 mit eigener jsdom-Umgebung
  (`@jest/environment-jsdom-abstract` + jsdom 29.1.1, parse5 8.1.1), `overrides` für parse5/glob/minimatch.
  Audit 0 Funde; Audit und Jest laufen beide und entscheiden gemeinsam.
- **Games-PHP:** aus dem Branch, nicht fest. Deklarierte Matrix wie Dev-CI; andere Branches (5.3) als
  angekündigter Zusatzlauf mit der Mindestversion des Moodle-Checkouts. Keine Erweiterung der Supportmatrix.
- **A – ein Plan für alle Szenen:** `scene_layout_plan()` aus einem Snapshot; Permutationen jeder Länge.
- **B – Beleg ist der eigene Abgabe-Datensatz** (`answer_submitted` im Spiel-Eventlog), gegengeprüft am
  Versuch, wo er noch existiert. Nähe einer anderen Antwort zählt nicht; ohne Datensatz getrennt mit Grund.
- **C – Schuld = Lösung + geplante Belohnung**, beides mit der Lösung unter der Profilsperre geschrieben
  (`solveid`, `rewardplan`); alle Pfade vergleichen diese Bindung. Ein neuer Solve derselben Szene kann
  zwischen Grant-Fehler und Notiz nicht eintreten (Szenensperre) – das Szenario prüft das jetzt.
- **D – Refresh in der Check-Kette**, Sperre bis dahin; ohne Refresh bleibt der Check gesperrt.
- **E – Redaktion an der Quelle**, ein Regelsatz (`redact_artifacts.py --text/--stream`) auch für Summary,
  Annotationen, Berichte und Joblog.
- **F – Core-Ausnahme exakt:** 400, POST, Präferenz, Wert '', exakter Statustext; je Ablehnung ein Fehler.

## Prüfungen (lokal)

PHPUnit 4.5/PG, 5.0/MariaDB, 5.2/PG je 496 Tests; Behat 37/37; Jest 131; Races 22/22 (4 neu) PG und
MariaDB; Browser rest/Recovery/Collaboration; Games-E2E vollständig. Gegenproben der neuen Tests auf
`27390e52` rot (PHPUnit 9/9, Jest 14, Race `pending_vs_reward_change` 4/7).

Games-E2E lief einmal parallel zu PHPUnit auf zwei Kernen: 5 Zeit-Tests rot (früher Rahmen, langsame
Zusatzanfragen, #5-Lockhalter, ausgelöst durch den Engine-Start nach mehr als 7,75 s). Dieselben 5 Tests auf
dem unbelasteten Rechner grün. Zwei weitere Zeitfälle waren auch einzeln rot: Firefox „#20 slow optional
requests“ (Flash nach 9 s, Engine-Start nach dem 8-s-CSS-Fallback) und Collaboration „game shell replaces the
plain quiz view“ (Versuchsseite erst nach ~44 s). Beide sind auf dieser Umgebung mit dem unveränderten Code
von `27390e52` ebenso rot – keine Regression dieser Runde; die maßgebliche Bewertung ist der CI-Lauf.

## Grenzen

- Issue-Seiten nur als zwischengespeicherte Kopie vom 03.11.2026 erreichbar; maßgeblich Abschnitt 4 des Auftrags.
- CI-Läufe startet der Auftraggeber; Dev, Collaboration und Games (Dispatch, 4.5, SME main) auf dem finalen Commit.

# Session 016 — Re-Audit 2026122300: Abschlussauftrag und Moodle 5.3

**Status:** abgeschlossen
**Version:** 2026122400
**Ausgangsstand:** `develop` bei `8173a18e` (2026122300). Nichts gepusht oder committet; Abgabe ab jetzt nur noch als
Code-ZIP, Kommentar und Nachweise.

---

## Auftrag

`StackMathGame_Reaudit_2026122300_Abschlussauftrag_2026-12-23` und `StackMathGame_GitHub_Repository_Einstellungen_2026-12-23`.
Offen: #9, #18, #20, #21, #22, #24, #30, #31, #32, #33. Neu: Moodle 5.3 wird unterstützt.

## Entscheidungen

- **B – Ausschluss statt Übereinstimmung.** Ein passender Datensatz beweist nichts, solange ein anderer denkbar ist.
  Zwei festgehaltene Tatsachen schließen das aus: Der Versuch war zum Zeitpunkt T der offene (ein Spieler hat je Quiz
  nur einen, und nur ein offener nimmt Antworten an), und das Log enthält genau so viele Einsendungen, wie der Eintrag
  zählt. Fehlt eine davon, bleibt der Eintrag getrennt. Alles pauschal zu trennen wurde verworfen: Es hätte belegbare
  Lösungen gekostet.
- **C – offen lassen statt raten.** Eine alte Schuld ohne festgehaltene Menge wird nur bezahlt, wenn die Konfiguration
  nachweislich älter ist als die Lösung. Sonst bleibt sie sichtbar offen; `cli/open_rewards.php` löst sie einzeln auf.
- **E – lesen statt suchen.** Die Redaktion liest Objekte. Was einen Zugangsnamen nennt und nicht lesbar ist, wird
  zurückgehalten.
- **#33 Datenbankversion an einer Stelle:** `start-db.sh` wählt nach `MOODLE_BRANCH`.
- **5.1 bleibt ohne Zusage.** `supported` kennt nur einen Bereich; README sagt, was getestet ist.
- **#31** zwei Listen: SBOM (erklärt, aufgelöst zum Datum) und Laufmanifest (tatsächlich benutzt).
- **#32** kein neues Gate; der Report muss aber zum beurteilten Quelltext gehören (Stempel mit Prüfsummen).

## Unterwegs gefunden

- Der Games-Workflow legte die Plugins ab Moodle 5.1 neben den Code (`moodle/` statt `moodle/public/`), servierte den
  falschen Ordner und installierte Moodles Composer-Bibliotheken nicht. 5.2 und 5.3 wären dort nie gelaufen.
- Versteckte HTML-Felder (`<input name="sesskey" value="…">`) in Traces wurden bisher nicht redigiert.
- k6 lief in der jeweils neuesten Version; jetzt fest.
- 5.3 im Browser: Moodle meldet laufende Anfragen jetzt als `core/ajax:call` statt `jq`. Die Bühne wartete deshalb wieder bis
  zu vier Sekunden auf eigene Zusatzanfragen. Aufgefallen nur in Firefox auf 5.3.
- 5.3 in Behat: Der Schritt zum Quizmenü kannte nur das alte `<select>`; das Plugin selbst war in Ordnung.
  Danach wartete er nicht auf den Eintrag und las das zugeklappte Menü als leer.
- 5.x in den Games-Abläufen: Der Testtreiber kannte nur 4.5; Fragensammlungen, „Add content“ und Sammlungswechsel kamen dazu.

## Prüfungen und Grenzen

- PHPUnit 563 Tests grün auf 4.5/PG 16, 5.0/MariaDB 10.11, 5.2/PG 16, 5.3/PHP 8.3/PG 17 und 5.3/PHP 8.4/MariaDB 11.4.
- Behat 37/37 auf 4.5 und 5.3; Races 25/25 auf vier Datenbanken; Jest 156/156; CI-Selbsttest 247/247.
- Browser 17/17 je Chromium und Firefox auf 4.5 und 5.3; Collaboration 9/9; Games über die Oberfläche 68 bestanden, 1 bekannter
  Skip, auf 4.5 (PHP 8.2) und 5.3.
- Paket frisch, aus 2026122300, Backup/Restore und Rückweg auf vier Datenbanken, dazu Core 5.2 → 5.3.
- Mischlast auf nginx/PHP-FPM: warm Lesen p95 0,29 s, Antworten 0,54 s. Mit leerem CAS-Cache Antworten p95 21,5 s: Jeder Prozess
  rechnet dieselbe neue Antwort selbst. Das begrenzt STACK/Maxima; ob das Ziel auch kalt gilt, entscheidet der Auftraggeber.

Grenzen: Die geänderten Workflows sind noch nicht auf GitHub gelaufen. Der Games-Lauf 51424476151 am alten Stand endete rot,
Ursache ohne Log ungeklärt. 5.1 ist nicht getestet. #30 AK11, D03, D06-Sichtprüfung und D07 warten auf die finalen Assets.

# Session 015 — Re-Audit vom 23.12.2026 auf `5d103dad`: Restaufgaben B–G, #31–#33

**Status:** abgeschlossen
**Version:** 2026122300
**Ausgangsstand:** `develop` bei `5d103dad` (2026122200). Nichts gepusht oder committet; Abgabe als
Patch, Code-ZIP, Release-ZIP, Kommentar und Nachweise.

---

## Auftrag

`StackMathGame_Reaudit_2026122200_Produktionsreife_Nacharbeitsauftrag_2026-12-23` mit Einzelkriterienregister v1.2
und CI-Log `138591392280` (Games-Zusatzlauf 5.3: Abbruch, weil PostgreSQL 16 statt 17 lief). Elf Issues: #5, #9,
#18, #20, #21, #22, #24, #30 und neu #31, #32, #33.

## Entscheidungen

- **B – Beleg ist der Request, nicht die Nähe.** Ohne den eigenen Versuch gibt es kein Datum, das Eintrag und
  Datensatz verbindet; solche Altstände werden getrennt und neu gespielt, nicht zugeraten. Alternative
  („einziger Kandidat zählt“) verworfen: genau das war der Fehler.
- **C – die Menge gehört zur Schuld.** Der Plan der Lösung zahlt; Konfigurationsänderungen wirken auf spätere Lösungen.
- **F – die Seite, nicht die Engine, hält den Rahmen.** Ein CSS-Zeitgeber kann nicht wissen, ob noch etwas kommt.
  Ein Inline-Skript kann es und gibt genau einmal nach. 30 s sind die bisherige Grenze der Engine, nicht neu.
- **F – Zusatzdaten nachreichen** (`onLate()`), statt auf sie zu warten.
- **Collaboration:** CAS-Speicher im Seed füllen. Kein längeres Warten im Test.
- **E – ganze Blöcke statt Zeilen.** Gehalten wird höchstens 200 Zeilen; danach gilt: im Zweifel nicht zeigen.
- **Lastworkflow „external“ entfernt**, nicht repariert.
- **#33 Mindestversionen = getestete Versionen.** Strenger als nötig, aber belegt.
- **#32 kein neues Gate.** Schwelle 50 % bleibt; weitere Ziele entscheidet der Auftraggeber.
- **Moodle 5.3** bekommt im Zusatzlauf seine PostgreSQL-Version, bleibt aber außerhalb der Supportmatrix.

## Unterwegs gefunden

- Rangliste auf der Startseite: Vergleich `int === SITEID` (Zeichenkette) griff nie.
- `api.php`: falscher Klassenname vor `validate_context()`.
- Die Engine wartete auf ihre eigenen Requests (`jq`-Marke von Moodle).
- One-shot-Animationen endeten auf einem leeren Bild; die Ausrüstung der Heldenstufe wurde nie gezeichnet.
- Zwei Schutzstellen ohne eigenen Test (Mutationsprüfung): Ledger gegen Doppelzahlung, Startseite.
- Letzte Runde: PHPDoc-Gate war rot und wurde als grün gemeldet.

## Prüfungen (lokal)

PHPUnit 4.5/PG, 5.0/MariaDB, 5.2/PG je 551 Tests; Behat 37/37; Jest 155; Races 25/25 (3 neu) auf PG und MariaDB;
Browser je 17/17 in Chromium und Firefox; Collaboration 9/9; Games-E2E 68 grün, 1 Skip; alles im ersten Durchlauf und
nacheinander, nicht parallel zu PHPUnit. PHPDoc, Codechecker, PHPStan, Source-to-Sink ohne Funde. Release-Paket auf
PG/4.5 und MariaDB/5.0 frisch, als Upgrade und mit Rückweg. Gegenproben auf `5d103dad`: PHPUnit 15/16, Jest 22, drei Races rot.

Lastmessung mit 25 Spielern auf zwei Kernen: kein Fehler, Lesen p95 2,09 s bei einem Ziel von 2 s – knapp verfehlt, Ziel
nicht nachträglich geändert.

## Grenzen

- GitHub-Workflows sind hier nicht ausführbar; geprüft sind Syntax und Regeln. Die CI-Läufe startet der Auftraggeber.
- #30: finale lizenzierte Assets, Kontaktbögen/Panorama und das eine Video D03/D07 fehlen weiterhin.
- Zu klären: Schalter „Private vulnerability reporting“ im Repository (auf ihn verweist `SECURITY.md`), weitere Coverage-Ziele.

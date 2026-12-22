# Session 013 — Re-Audit vom 21.12.2026 auf `06d4d7c1`: acht offene Issues

**Status:** abgeschlossen
**Version:** 2026122100
**Ausgangsstand:** `develop` bei `06d4d7c1` (2026121700). Nichts gepusht oder committet; Abgabe als
Patch, Code-ZIP, Kommentar und Nachweise.

---

## Auftrag

Nacharbeitsauftrag `StackMathGame_Reaudit_2026-12-21_2026121700` mit CI-Log `136546552566` (Games-E2E).
#15 geschlossen. Offen: #5, #9, #18, #20, #21, #22, #24, #30 mit 34 Kriterien. Arbeitsstränge A–H.
Externe Blocker laut Auftrag: #5 (AK-E01, AK-E13, Ursachen-DoD des historischen Vorfalls) und #30
(finales v4-Artwork mit Rechten, ein Video D03/D07).

## Entscheidungen

- **A – ein Eigentümer je Eintrag.** Erst behält jede Szene den Eintrag, den sie an Ort und Stelle hält
  (fester Slot: Eintrag seiner Frage; Zufalls-Slot: Eintrag einer Pool-Ziehung), dann bekommen
  verschobene Fragen einen Eintrag, den niemand besitzt. Eine Abgabe verschiebt oder entfernt nur, was
  ihrer Szene gehört; alles andere unter ihrem Schlüssel bleibt als `replaced`-Spur. Scheitert die
  Gruppenprüfung, bleibt das Spiel aus.
- **B – Migration nach dem Persistenzvertrag.** Die Evidenz wird ohne Sperre berechnet, geschrieben wird
  je Profil unter seiner Sperre auf frischem Stand (`modify_progress`), nur für Einträge, deren
  Abgabefelder unverändert sind. Nummern nach zeitlicher Ordnung, auch wenn der Task spät läuft.
- **C – nur das eigene Abgabefenster belegt.** Zwei Minuten vor dem Zeitpunkt des Eintrags, nichts
  danach, nichts lange davor. Entscheidungen des 2026121700-Laufs werden neu geprüft.
- **D – jede Schuld hat eine Identität.** Notiz-ID oder, ohne Notiz, die Lösung (`solvedorder`);
  Altaufgaben ohne beides zahlen nur Altnotizen. Endgültige Entscheidungen und das Löschen einer Notiz
  unter der Profilsperre, nur die eigene Notiz.
- **E – gespeichert ist gespeichert.** `qesaved` trennt „nicht gespeichert“ (nativer Fallback wie
  bisher) von „gespeichert, aber nicht gewertet“ (Anzeige des gespeicherten Stands, kein zweiter POST).
- **F – Redaktion ohne Lücken bekannter Formen, fail closed für unbekannte.** Jeder Upload wartet auf
  eine erfolgreiche Redaktion.
- **G – Games-E2E.** In der vollständigen Suite lokal reproduziert. Ursache ist Moodle-Core: der
  Kategorienfilter der Fragensammlung speichert die Präferenz
  `qbank_managecategories_includesubcategories_filter_default` mit `''`, Moodle antwortet 400 „Invalid
  parameter value detected (Invalid value for preference …: '')“, und die unbehandelte Ablehnung erscheint
  als Seitenfehler ohne Stack. Ausgenommen wird sie nur noch, wenn sie nachweislich diese Ablehnung ist
  (gleiche Seite, kein Stack, Text = Status-Text der fehlgeschlagenen Anfrage); jede Ausnahme wird gemeldet.

## Grenzen

- Issue-Bodies nicht direkt abrufbar (API in dieser Umgebung gesperrt); maßgeblich Abschnitt 4 des Auftrags.
- CI-Läufe startet der Auftraggeber.

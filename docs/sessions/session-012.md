# Session 012 — Re-Audit vom 16.12.2026 auf `f1a024ab`: Nacharbeit für neun offene Issues

**Status:** abgeschlossen
**Version:** 2026121700
**Ausgangsstand:** `develop` bei `f1a024ab` (Tree `894a3d05`, CI-Fix aus Session 011).
Nichts gepusht oder committet; Abgabe als Patch, Code-ZIP, Kommentar und Nachweise.

---

## Auftrag

Nacharbeitsauftrag `StackMathGame_Reaudit_2026-12-16_2026121600` (16.12.2026). Geschlossen: #16, #28.
Offen und Gegenstand dieser Runde: #22, #24, #9, #21, #30 (A/C), #18, #5, #15, #20 (B). Externe
Blocker laut Auftrag: bei #5 die historische Ersatzentscheidung durch den Auftraggeber, bei #30 das
finale v4-Artwork und das D03/D07-Video. Alles andere war technisch zu erledigen.

## Entscheidungen

- **Eintrag gehört zur Frage, nicht zum Platz.** Ein Szenen-Eintrag gilt für den aktuellen Slot nur,
  wenn seine Frage dort steht (fester Slot) oder eine Ziehung des Zufalls-Slots ist. Ein Slot ohne
  eigenen Eintrag hat keinen Speicherschlüssel; Ledger, Belohnung und Retry bekommen keinen
  Phantomschlüssel mehr. Gelöst heißt: gespeicherte Lösung oder bester Bruchteil; nur Altbestände ohne
  beides fallen auf den Fragezustand zurück (`complete` ist beantwortet, nicht gelöst).
- **Eine Profil-Identität je Abgabe.** Die Profil-ID wird vor der Sperre festgehalten, unter der
  Sperre werden Profil, Label und Szene neu gelesen; jede Abweichung beendet die Abgabe ohne Schreiben
  (`submitanswerchanged`). Ausstehende Grants werden unter der Profilsperre geplant und tragen eine
  ID; Retry und Aufgabe gelten nur dieser Schuld.
- **Zuordnung nur mit Beleg aus dem Versuch.** Der Upgrade-Schritt 2026121700 prüft Szenen ohne
  eigene Frage und frühere Vermutungen gegen die Versuchsschritte bis zum gespeicherten
  Lösungszeitpunkt (120 s Toleranz). Genau eine Frage gelöst (bzw. beantwortet) → zugeordnet; sonst
  bleibt der Eintrag mit Grund unter `unattributed`. Zufalls-Slots eingeschlossen. Was historisch
  ersetzt werden soll, entscheidet der Auftraggeber (#5, externer Blocker) – der Schritt löscht nichts.
  Die Entscheidung läuft als Adhoc-Task, den der Upgrade-Schritt einreiht: Während eines Upgrades sind
  alle Caches abgeschaltet, und die Question Engine lädt dann nach zwei, drei Fragen nur noch
  „fehlender Fragetyp“ – auf der Kopie einer echten Site blieben so 55 von 68 Szenen ohne Beleg.
- **Gruppenkonflikte sind nicht ausführbar.** Fragetyp-, Ziel- und Levelkonflikte werden beim
  Speichern des verursachenden Slots abgelehnt und halten das Spiel an (Prerequisite-Fehler).
- **Native Fallback nur für den beantworteten Slot.** Nur dessen eigener Prüfknopf; die Felder der
  anderen Fragen gehen nicht mit. Ohne eigenen Knopf wird nichts gesendet, die Eingabe bleibt.
- **Kein Retry in der Collaboration-Suite.** Jeder Worker spielt als eigener Student; ein doppelter
  Versuchsstart ist ein Fehler mit Moodles Fehlertext.
- **Logs im Joblog nur redigiert, fail closed** (`.github/show-redacted.sh`).
- **Begleiter nach Erwerb, passend zum Limit.** Reihenfolge = Zähmungsnummer (`tameseq`); Größe nach
  dem Limit des Designs, damit 5 bzw. 7 in die linke Bühnenhälfte passen. Narrative je Sprache.

## Belege

Alle Läufe mit ID im Nachweis-Index (`index.tsv`); Ergebnisse und Abschlussmatrix im Kommentar.
Gegenbeweise auf `f1a024ab` für den Native-Fallback (Browser und Jest), das Begleiter-Limit (Browser)
und die fail-closed-Redaktion (Workflow-Muster).

## Grenzen

- Die Issue-Texte waren in dieser Umgebung nicht abrufbar (API und Seiten liefern 403 bzw. eine
  veraltete Kopie); maßgeblich waren die wörtlichen Listen des Auftrags.
- CI-Läufe (Dev, Collaboration, E2E Games mit SME) startet der Auftraggeber; lokal nachgestellt.
- Artwork und Video für #30 bleiben extern.

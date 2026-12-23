# local_stackmathgame — load tests

Two plans with different jobs. The read plan asks "does it stay fast", the race plan asks "does
it stay correct". Both need a live, seeded site.

## Seeding

```bash
make load-seed                 # seeds a course + quiz + token, stores tests/load/.load-env
# or directly:
eval "$(php tests/load/seed_large.php 8)"   # 8 = number of quiz slots
```

`seed_large.php` creates a course, a quiz using `preferredbehaviour = stackmathgame` with one
question per page, enables the game, builds the question map, and mints a REST token for an
enrolled student. It prints `BASE_URL`, `COURSEID`, `CMID`, `QUIZID`, `SLOTS` and `TOKEN`.

The token is unavoidable. The endpoints under test are web services rather than pages, and the
plans have to exercise the same calls `game_engine.js` makes — those all go through
`/webservice/rest/server.php`.

The seed fills the slots with plain short-answer questions. The measured endpoints read
configuration and profile state; they do not evaluate answers, so Maxima is not needed. For a
STACK-backed run, import your own STACK questions into the seeded quiz before starting the
plan — the plans do not care which question type sits in a slot.

## stackmathgame-read-endpoints.js / .jmx — read plateau

Keeps `VUS` users active for `DURATION`, reproducing the whole attempt-page bootstrap on every
iteration: `get_quiz_config`, `get_profile_state`, `get_narrative` and `prefetch_next_node`.

The bootstrap is reproduced as a whole rather than one endpoint at a time on purpose:
`game_engine.js` fires all four at once, so measuring them separately
would report a latency the player never experiences.

```bash
# The seed file was sourced above, so the values are in the environment and k6 reads them there -
# not on the command line, where a process list would show the token.
export BASE_URL QUIZID TOKEN VUS=25 DURATION=90s
k6 run tests/load/stackmathgame-read-endpoints.js

make jmeter                    # JMeter twin, parameters from .load-env
```

A Moodle web service answers HTTP 200 even when it raises an exception, so both plans assert on
the absence of an `exception` key rather than on the status code alone.

`prefetch_next_node` calls `question_map_service::ensure_for_cmid()` on every request, so it is
the endpoint where a missing index shows up soonest. Watch its p95 separately.

## stackmathgame-capacity-race.js — concurrency / write gate

Many simultaneous submissions of the **same** answer to the **same** slot compete to be
rewarded. This is the complement to the PHPUnit tests for issue #5: those can prove that a
second, sequential submission grants nothing, but they cannot prove mutual exclusion. A single
PHP process reads and writes the profile inside one database session, so its read-modify-write
always sees its own earlier write. Only genuinely parallel requests can interleave between the
"already solved?" check and the XP increment.

The gate is the plugin's behaviour, not the latency: XP may grow by the reward of one solve,
never by a multiple of it. That is checked in `teardown()` against the profile, because every
parallel submission of an already-solved question is a legitimate HTTP 200 — the invariant does
not live in the response codes.

Run it through the wrapper - the CI workflow (`load-k6.yml`) does the same, so local runs and CI
pass exactly the same parameters (issue #19: CI once passed neither `VERIFYTOKEN` nor
`FIELDPREFIX` and the race stopped in its setup):

```bash
php tests/load/seed_capacity.php > /tmp/cap.env          # fresh fixture, reward > 0, open attempt
tests/load/run_capacity_race.sh /tmp/cap.env --summary-export=k6-capacity-summary.json
```

The wrapper reads every value from the seed file, masks the tokens in GitHub Actions logs and
hands on k6's exit status unchanged. Negative check of the oracle: with `FAULT=teardown-profile`
the final profile read fails after a successful setup and race - the run must fail (k6 exit 107,
"Race-Orakel: unreadable"):

```bash
php tests/load/seed_capacity.php > /tmp/cap-neg.env
FAULT=teardown-profile tests/load/run_capacity_race.sh /tmp/cap-neg.env   # exit != 0 expected
```

## Gemessene Ergebnisse

Auf einem GitHub-Runner, September 2026.

### Leseplan (k6)

```
5750 Anfragen, 0 Fehler, 5748 von 5748 Checks bestanden
p95 363 ms, Median 105 ms, Maximum 1600 ms, 62,8 Anfragen/s
```

### Leseplan (JMeter)

```
6014 Samples, 0 Fehler
get_quiz_config      p95 577 ms
get_profile_state    p95 555 ms
prefetch_next_node   p95 583 ms
Quiz-Ansicht         p95 1007 ms  (enthaelt den Asset-Injection-Hook)
```

Die drei Webservices liegen dicht beieinander - kein Endpunkt faellt aus dem Rahmen, auch nicht
`prefetch_next_node`, das bei jedem Aufruf `question_map_service::ensure_for_cmid()` ausfuehrt.
Die 303er der Quiz-Ansicht sind Weiterleitungen, keine Fehler.

### Race-Plan: diesmal mit echter Gleichzeitigkeit

```
30 Iterationen, alle angenommen, 0 Fehler
mittlere Dauer 4,02 s, 5,81 Iterationen/s, Gesamtdauer 5,2 s
```

Aus Durchsatz mal Bearbeitungszeit folgt eine **mittlere Gleichzeitigkeit von rund 23 Anfragen**:
praktisch alle 30 waren zur selben Zeit in Bearbeitung. Das ist die Kontention, die lokal nie
zustande kam - und die XP stiegen trotzdem nur um die einfache Belohnung.

Damit ist die At-most-once-Garantie unter echter Last belegt. Welcher der beiden Schutzmechanismen
sie traegt - der Lock in `submit_answer` oder die Deduplizierung identischer Antworten durch die
Question-Engine - trennt auch dieser Lauf nicht; siehe den Abschnitt unten.

## Was der Race-Plan nicht zuordnet

Ein Kontrolllauf mit neutralisiertem Lock lieferte dasselbe Ergebnis. Der Grund steht in der
Datenbank: nach dreissig Absendungen hatte der Versuch **zwei** Antwortschritte, nicht dreissig.
Moodles Question-Engine verwirft eine identische Wiederholung derselben Antwort, es entsteht kein
neuer Schritt, die erreichte Wertung aendert sich nicht - und ohne Wertungsaenderung zahlt
`calculate_submit_deltas()` nichts aus.

Der Lock ist damit nicht widerlegt, aber auch nicht als tragend nachgewiesen. Um ihn gezielt zu
pruefen, muessten die parallelen Anfragen *verschiedene* richtige Antworten auf dieselbe Frage
schicken, sodass jede einen echten neuen Schritt erzeugt.

## Thresholds

Nicht mehr geraten, sondern aus den Messungen oben abgeleitet:

| Schwellwert | Wert | Begruendung |
|---|---|---|
| `http_req_failed` | < 1 % | gemessen 0 %; alles darueber ist eine echte Regression |
| `http_req_duration` p95 | < 1000 ms | rund das Dreifache der gemessenen 363 ms |
| `iteration_duration` p95 | < 2500 ms | der Bootstrap feuert vier Aufrufe gleichzeitig |
| JMeter-Dauerassertion | < 2000 ms | gemessen p95 583 ms |

Der alte Wert von 2000 ms fuer `http_req_duration` haette eine Verfuenffachung der Latenz
stillschweigend durchgelassen. Wer auf deutlich schwaecherer Hardware misst, sollte die Werte neu
bestimmen statt sie anzuheben - ein Schwellwert, der jede Messung besteht, ist keiner.

### Race-Plan, 3. November 2026 (lokal, PHP-Builtin-Server, PostgreSQL 16)

Das Orakel verlangt jetzt **genau eine** Vergabe pro Szene (`tests/load/race_oracle.js`, Issue #19):
zu viel ist Farming, nichts ist ein Lauf, der nie gelöst hat, und ein unlesbares Profil beweist
nichts.

```
Gleiche Szene:    30 VUs, 30/30 angenommen, 0 Fehler, XP 0 -> 10 (erwartet genau 10)   -> ok
Gegenprobe:       falsche Antwort, 10 VUs, Zuwachs 0                                  -> Abbruch "no-award", Exit 107
Sechs Szenen:     NODES=6, 30 VUs, 30/30 angenommen, XP 0 -> 60, Punkte 150, alle 6 gelöst -> ok
```

Sechs Szenen desselben Profils parallel (Issue #22): ohne profilweite Sperre konnte eine
Schreiboperation die einer anderen überschreiben (statisch begründet, nicht vorher gemessen); mit
der Sperre sind alle sechs Lösungen und die volle Summe da.

```bash
NODES=6 php tests/load/seed_capacity.php > race.env && . race.env
k6 run -e NODES=$NODES -e FIELDPREFIX=$FIELDPREFIX -e ANSWER='x^3' ... tests/load/stackmathgame-capacity-race.js
```


### Race-Plan, 15. Dezember 2026 (lokal, PHP-Builtin-Server mit 8 Workern, PostgreSQL 16)

Orakel (Issue #19): nur endliche ganze Zahlen, `null`/leer gilt als unlesbar, frische Fixture
(Setup bricht ab, wenn eine Szene schon beantwortet ist), und jede Szene muss laut Moodles eigener
Quiz-API (`mod_quiz_get_attempt_data`, eigener Token `VERIFYTOKEN`) beantwortet **und** mit voller
Punktzahl bewertet sein. `seed_capacity.php` zeigt dafür Korrektheit und Punkte während des
Versuchs an und gibt `VERIFYTOKEN` aus. Die Antwort umfasst alle vier Teile der Fixture-Frage
(`ANSWERS`, JSON).

```
Gleiche Szene:   30 VUs -> XP 0 -> 10, Szene "complete" 5.00/5            -> ok, Exit 0
Sechs Szenen:    NODES=6, 30 VUs -> XP 0 -> 60, alle 6 "complete" 5.00/5  -> ok, Exit 0
Gegenproben (jede Exit 107):
  falsche Antwort                -> no-award
  nur ein Teil von vier richtig   -> no-award (5 XP Teilpunkte statt 10)
  falsches Feldpräfix (kein Submit kommt an) -> no-award
  EXPECTED_XP zu niedrig (5)     -> over-award
  EXPECTED_XP = 0 / "abc"        -> Setup bricht ab
  bereits gelöste Fixture        -> Setup "Fixture nicht frisch"
  ungültiger Token               -> Setup "Profilstand nicht lesbar"
```

Der Lauf deckte einen echten Fehler auf: Bei mehrteiligen Fragen zählte der Teil, der zuletzt
bewertet wurde, als ganze Frage - ein richtiger Teil von vier zahlte die volle Belohnung. Behoben in
2026090258 (`submit_answer::raw_fraction()`).

### Profil-Wettläufe (`profile_race.php`, Issue #22)

Echte parallele PHP-Prozesse auf einem Profil:

```bash
php tests/load/profile_race.php create   # 12 erste Anfragen gleichzeitig -> genau 1 Profil
php tests/load/profile_race.php reset    # Szenen von Quiz B schreiben, während Quiz A zurückgesetzt wird
php tests/load/profile_race.php nodes    # 6 Prozesse, verschiedene Szenen eines Profils
```

Gegenprobe mit dem Code von `d909bd54`: `create` scheitert (Schreibfehler am eindeutigen Index),
`reset` mit `SCENES=500` verliert 196 von 500 Szenen; mit 2026090258 alle Läufe ok.


## measure_privacy_export.php — memory of the privacy export (issue #27)

```bash
php local/stackmathgame/tests/load/measure_privacy_export.php --events=50000
```

Creates a throwaway user with that many log rows, runs the plugin's privacy export through Moodle's
real content writer and prints the peak memory it added. 15 December 2026, Moodle 4.5.17, PHP 8.3,
PostgreSQL 16:

```
events     before (one array, 8d69cf6)   now (parts of 500)
 5 000          16.9 MiB                      2.5 MiB
20 000          65.5 MiB                      2.5 MiB
50 000         162.4 MiB                      2.5 MiB
```

## ../security/get_guard.php — GET changes nothing (issue #27)

Through the web server, as a browser: logs a teacher in, reads the session key from a page, sends
the changing flow actions as GET *with* that key (must be refused as POST-only), opens the read
paths, and compares a fingerprint of every game table before and after; a POST of the same change
is the positive control. The password comes from `SMG_GUARD_PASS`, never from the command line.

## seed_mixed.php + stackmathgame-mixed.js — one class, reading and writing

The combined measurement: 25 players at once, each with an own attempt in a 30-scene quiz, 400 solved
scenes elsewhere in the campaign and 5000 log rows. Eight of ten requests read, two answer and are marked
by STACK. Reports median, p95, p99 and the failure rate.

```bash
(umask 077; php tests/load/seed_mixed.php > /tmp/mixed.json)      # holds tokens
k6 run -e SEED=/tmp/mixed.json -e SCENES=4 -e THINK=5 tests/load/stackmathgame-mixed.js
```

What is wanted for the intended use - a seminar group of 25 to 30 playing at the same time: reading
requests p95 below 2 s, answers (STACK marks four inputs) p95 below 8 s, fewer than 1 % failures. The
figures of a development machine with two cores and PHP's built-in server say something about the plugin's
own cost, not about a production server.

## measure_attribution.php — the repair of old profiles

Time, reads and memory of the scene attribution for profiles with up to 300 entries and 200 000 log rows.

# Changelog

## 2026122400

Re-audit of 23 December 2026 on `8173a18e` (open: #9, #18, #20, #21, #22, #24, #30, #31, #32, #33). New: Moodle 5.3.

### Moodle 5.3 is supported (#33)
- `version.php` names 4.5 to 5.3. The CI matrix runs 5.3 with PHP 8.3 and 8.4 on PostgreSQL 17 and MariaDB 11.4 (the
  versions 5.3 requires); the older lines keep their databases. `.github/start-db.sh` is the one place that
  says which. The release package is installed on 4.5 and on 5.3 in Main CI.
- The stage waited up to four seconds for the game's own slow requests on 5.3: Moodle marks running requests by
  a new name there. The engine knows both.
- Test helpers used what 5.3 removed or moved (token function, Composer folder, the quiz menu as a select). Dev CI
  runs Behat on 4.5 and 5.3. The step for the quiz menu waits for the entry and reads the closed menu too.
- The browser journeys create their questions and quizzes through the interface; they now also know the question
  banks, the "Add content" menu and the bank switch of Moodle 5.
- The Games workflow put plugins beside the code on Moodle versions with a `public/` folder and lacked Moodle's
  Composer libraries. It now finds the code folder itself (`.github/moodle-layout.sh`), so 5.2 and 5.3 can be
  dispatched.

### Old scene entries: only when nothing else is possible (#22, #9, #21, #24)
- A log record that matched in every respect was taken as the one that wrote the entry. Another question
  answered right in the same second would match too. Now two recorded facts have to exclude that: the attempt
  was the one open at that moment (a player has only one per quiz), and the log holds exactly as many
  submissions as the entry counts. New reasons: `notopen`, `incomplete`.
- Profiles decided by the 2026122300 task are checked again, once. Points, items and order are not touched.

### Old rewards of unknown quantity stay open (#24, #21, #9)
- A reward still owed from before 2026122300 was paid with the number configured today. Now it is paid when the
  settings are older than the solve; otherwise it is kept open, logged once (`grant_open`) and settled with
  the new `cli/open_rewards.php`. New solves are not affected.

### Public logs and artefacts (#18)
- The redaction reads objects instead of matching patterns: nested objects before the value, braces, quotes or
  escapes in it, arrays of pairs, printed maps, credentials that are objects themselves. Also new: hidden
  HTML fields, multipart forms, XML and `name:`/`value:` lines. A structure that names a credential and cannot
  be read is withheld.

### CI, coverage, installation (#31, #32, #33)
- The two summary jobs are called **CI Dev complete** and **CI Main complete**; GitHub tells required checks apart
  by name only.
- The coverage gate refuses reports that name every file but measured nothing, figures that contradict their
  lines, duplicates, and - by a stamp with checksums - reports of other code. JavaScript likewise.
- `.github/install-release.sh` takes no failed command for a success any more: upgrade and schema check count
  with their exit codes, every mode is compared with its own version, manifest and checksum are required.
- The SBOM also lists the Moodle lines, the resolved plugin versions, what moodle-plugin-ci installs, PHPStan,
  Semgrep, vnu-jar, k6 and Maxima; each PHPUnit job writes down what it really used (`run-manifest.json`).
  `docs/DEPENDENCIES.md` assesses the findings in Moodle's tools by group. k6 has a fixed version.

## 2026122300

Re-audit of 23 December 2026 on `5d103dad` (open: #5, #9, #18, #20, #21, #22, #24, #30, new #31, #32, #33).

### Before upgrading
- `version.php` now names the oldest **tested** versions of the required plugins: qtype_stack 2026111800,
  qbehaviour_stackmathgame 2026090229, filter_shortcodes 2026102000. Moodle asks for an update of an
  older one first. `docs/OPERATION.md` describes installing, upgrading, backing up and going back.

### Scene attribution only from the request that wrote the entry (#22, #9, #21, #24)
- The only log record near an old entry's time was taken as proof, even when its attempt was gone or it
  belonged to another question's later request, right or wrong. Now the record's own attempt has to exist
  and show a graded step of that question between the start of the request and the entry's time, with the
  mark the entry claims. Everything else is kept apart with its reason (`noattempt`, `notthisrequest`,
  `nosolve`, `nograde`, `conflict`, `ambiguous`, ...), including ledger, companion number and the question
  assumed before.
- Profiles the 2026122200 task has already decided are checked again, once (upgrade step 2026122300).
  Points, items and order are not touched.
- The log is read once per profile and quiz, not once per entry.

### An owed reward pays the quantity earned (#24)
- The plan written with the solve now holds the quantity as well, and the grant at the answer, the noted
  retry and the fallback pay it, whatever the configuration says by then; for `block_stash` and the local
  inventory. Another item is still refused as `itemchanged`, a deleted one as `foreignitem`.

### The stage from the first paint (#20, #5)
- A small script printed with the page holds the game's frame before Moodle's JavaScript arrives. The
  native question no longer flashes up when the engine needs more than eight seconds; it is shown once and
  for good when the engine cannot be loaded or has not arrived after 30 seconds.
- Slow optional requests (profile, narrative, way on) no longer hold the stage back: it stands after at most
  1.5 seconds without them and takes them when they arrive (`onLate()` in all three modes). The engine
  had also been waiting for its own requests as "scripts of the page".

### RPG encounters: movement, worlds, stages (#30)
- Taming plays windup, throw with one separately drawn tool (`hero.projectile`), the machine's reaction,
  recovery and celebration; a wrong answer the machine's own move. One-shots end on their last frame
  instead of an empty one. The state never waits for the picture; a new answer or leaving the page ends
  everything that is still playing; reduced motion shows the end state at once.
- Worlds are walked through: each scene of a level stands further along, a section (`enter`) leads from one
  world into the next, going back scrolls back. Heights, horizon and ground line of the pieces have to agree.
- The hero wears the gear of the stage reached (it was loaded but never drawn); a stage may bring its own
  movements, with a fallback. `anchorY` is used. A machine says in words and with a mark whether it is tamed.
- `cli/check_design.php` and `encounter_assets`: strip sizes, alpha channel, cut-off frames, ground line,
  seams. The placeholder design has tool and joining sections.

### Security and entry points (#5, #18, #31)
- Artwork is not served to guests, and that of a design switched off only to people with access to the Studio.
- The leaderboard shortcode's rule "not on the site home" compared a number with a string and never applied.
- The activity's context is validated by one direct call (a misspelt class name guarded it before).
- `docs/ENTRYPOINTS.md` lists every way in with its guard and test; each web service is tested with a
  guest, an outsider and a hidden activity.
- CI: read-only token, actions pinned to a commit, no credentials left in the checkout, a fixed
  moodle-plugin-ci; Dependabot; `SECURITY.md`, `CONTRIBUTING.md`, `docs/DEPENDENCIES.md`, SBOM.
- The filter for running test output judges whole objects instead of lines: names and values on separate
  lines, broken headers and cut values are caught, unfinished ones withheld. It also knows the job token.
- A Games run on a branch outside the matrix starts the PostgreSQL version that branch requires (5.3: 17).
- The Collaboration seed lets STACK compute its questions before the browser starts: the first test paid
  up to 44 of its 60 seconds for that and failed as "game shell missing".
- Load workflows: numbers checked, token masked first and passed in a private file. The "external" mode is
  gone - it never worked, and aiming load at a typed-in address has no place in a public repository.

### Quality (#32) and release (#33)
- Coverage counts every productive PHP file; the gate knows which files a report must have and refuses
  incomplete, empty or outdated ones. Statements are called statements. The floor of 50 % is unchanged.
  JavaScript coverage of all sources (`npm run coverage`), PHPStan level 5, source-to-sink rules and
  targeted mutants: `docs/QUALITY.md`, weekly reports in `quality-deep.yml`.
- `tools/build_release.sh` builds the installable package with manifest and checksum and refuses an unfit
  one; Main CI installs exactly that package. The package now contains the changelog and the documents a
  site needs. The support statement names the tested versions: Moodle 4.5, 5.0, 5.2.

## 2026122200

Re-audit of 22 December 2026 on `27390e52` (open: #5, #9, #18, #20, #21, #22, #24, #30).

### CI
- **Jest on a jsdom with a fixed parse5** (GHSA-wp8c-jm64-5g84, parse5 < 8.1.1; parse5 7 has no fixed
  release). `jest-environment-jsdom` pins jsdom 26 with parse5 7, so the tests now run on Jest 30
  through `@jest/environment-jsdom-abstract` with jsdom 29.1.1 (`tests/jest/jsdom_environment.js`, the
  documented way to bring one's own jsdom); `overrides` keep parse5 at 8.1.1 and glob/minimatch at
  fixed releases. `npm audit`: 0 findings. Jest 131 tests (the 120 before, of which 3 trouble-report tests were rewritten against the real collector, plus 14 new).
- **The audit no longer stops Jest.** Both run; either failing fails the step (Dev and Main CI), and
  Node 22 is set up for the step.
- **Games-E2E picks PHP for the branch it installs.** The declared matrix gets the Dev CI's PHP
  (4.5 → 8.2, 5.0 → 8.3, 5.2 → 8.4); any other branch is announced as an additional run outside the
  matrix and gets the minimum PHP its own checkout declares (`.github/php-for-moodle.sh`). A
  MOODLE_503_STABLE dispatch died in the installer on PHP 8.2 before.

### A permutation of scenes moves as a whole (#22, #9, #21, #24, #30)
- `profile_service::scene_layout_plan()` puts every scene's entry under its own current slot in one
  plan from one snapshot: every target key gets its scene's entry, every key left and not arrived at
  is removed, nothing else is touched. A reorder A 1→3, B 2→1, C 3→2 used to write A over C before C
  had moved when B was answered again. Checked for cycles of 3, 4 and 5 scenes, with an owed grant.

### Scene attribution from the submission's own record (#22 AK04)
- Evidence is the `answer_submitted` row the request that wrote the entry logged
  (`local_stackmathgame_eventlog`: attempt, slot, question, outcome) at T or within 30 s after; its
  question is the entry's question. Where the attempt still exists it must agree (quiz, user,
  question, a graded step up to T, a right answer for a solved entry) - `conflict`, `nosolve`,
  `nograde` otherwise. Nearness of another answer proves nothing: no record → `later`, `noevent` or
  `norecord`. The 2026122100 decisions (time alone) are checked again; the log row now also names the
  scene slot. Upgrade step 2026122200 queues the task.

### Debts bound to the solve that created them (#24, #21)
- A first solve writes its identity (`solveid`) and the reward planned for it (`rewardplan`) with
  the solve, under the profile lock. The grant at the answer, the owed note, the fallback task (when
  no note can be written - no live read any more), every retry and the neutralisation compare that
  binding. A reset and a new solve in between is another debt; a reward changed meanwhile is refused
  as `itemchanged`, never paid with the new item. Race scenarios for both bridge paths.

### A stored-only answer holds the check (#5, #20)
- The refresh after "stored, not counted" is part of the check's promise chain: the check stays locked
  until the question shows what is stored, the refresh targets the answered slot, and when the question
  cannot be refreshed the check stays locked and the player is asked to reload.

### Public diagnostics redacted at the source (#18, #5)
- `redact_artifacts.py --text` / `--stream`: the same rules for what a test writes publicly. The E2E
  step summary, failure report and annotations go through it (withheld when not safe); URLs in
  reports keep only plain parameter values; Playwright's own output reaches the job log line by line
  through the filter.

### Core exclusion narrowed to the documented case (#20)
- Excluded only: 400, POST, exactly `.../preferences/qbank_managecategories_includesubcategories_filter_default`
  without query, body `{"value":""}`, the exact core status text (with or without debug part), and an
  uncaught error without stack on the same page whose text is exactly that status text - one error per
  rejection. A 500, another value, method or text, or a prefix match stays red. Annotations are written
  after the classification.

## 2026122100

Re-audit of 21 December 2026 on `06d4d7c1` (open: #5, #9, #18, #20, #21, #22, #24, #30; #15 closed).

### One owner per scene entry (#22, #9, #21, #30)
- **A random slot and a fixed slot of the same question never share one stored success.**
  `profile_service::scene_keys()` first gives every scene the entry it holds in place (a fixed slot
  its question's entry, a random slot an entry of a pool draw), then moved questions an entry nobody
  owns. Before, the random slot and the fixed slot could both resolve to the same key.
- **A submit moves only what its scene owns.** The old key of a moved scene is removed; an entry under
  the scene's key that another scene owns goes to that scene; any other entry there is kept as a
  `replaced` trace (also an old entry without question). Entries of the same question owned by another
  scene are no longer deleted.
- **A page-group check that fails stops the game.** `prerequisite_checker` reports an error
  (`prereq_groups_unknown`) instead of "OK" when the check throws.

### Migration on a live site (#22, #24, #30)
- **The scene decision writes under the profile lock.** The adhoc task works out the evidence on one
  read, then changes each profile through `profile_service::modify_progress()` on a fresh read, only
  for entries whose submission fields are still the ones decided on (`skipped` otherwise). A reset or a
  deleted profile is not brought back.
- **Evidence is the submission's own window.** Only answers in the two minutes before the entry's
  time count; nothing after it (an answer 60 s later to another question was accepted before), and
  nothing long before (`noevent`). Decisions of the 2026121700 run are checked again.
- **Acquisition numbers in time order, also when given late.** Old successes come before scenes first
  solved between the upgrade and the task; numbered scenes keep their order (`renumbered` lists what
  moved). Under the profile lock. Profiles a 2026121700 run numbered out of order are put right once.
- Upgrade step 2026122100 queues the task (the 2026121700 step no longer does).

### Owed grants (#24, #21)
- **Every retry is bound to its debt:** its note's id, or - when no note could be written - the solve
  it came from (`solvedorder`). A task from before debts had an identity pays only a note of that era.
- **Final decisions under the lock.** A refusal or a debt to clear found on the first read is decided
  again under the profile lock; only this debt's note at this scene's entry is cleared, never the note
  of another scene of the same question.

### Native recovery (#5, #20)
- **A stored answer is never sent a second time.** `submit_answer` reports `qesaved`; when the question
  engine stored the answer and the game then refused to count it, `requiresnativefallback` is false and
  the client shows the stored state (`status_savednotcounted`) instead of a native POST.

### Diagnostics without secrets (#18, #5)
- Redaction: header names in any case, name/value objects in any field order (also escaped), headers
  as JSON keys; credentials in forms no rule rewrites (bearer, basic, other session ids) fail the scan.
- `.github/redact-or-withhold.sh` before every upload that had none (Dev and Main CI logs and Behat
  dumps, JMeter JTL, k6 summaries): redacted, or deleted and the job red.

### Games-E2E authoring (#20)
- Cause found: Moodle core's question bank category filter stores its "include subcategories"
  preference as `''`, core answers 400 ("Invalid parameter value detected (Invalid value for preference
  ...: '')"), and the unhandled rejection shows as an uncaught page error without a stack. It is
  excluded only when it is provably that rejection: same page, no stack, its text the status text of the
  failed request for that preference. Each exclusion is reported as context and as a test annotation;
  anything else still fails.

## 2026121700

Re-audit of 16 December 2026 on `f1a024ab` (open: #5, #9, #15, #18, #20, #21, #22, #24, #30).

### Rewards, identity and locks (#22, #24, #9, #21)
- **A moved or random slot no longer inherits another question's entry.** Scene entries are matched
  to the current slot by question (`profile_service::scene_keys()`); a random slot counts an entry
  only when its question is one of the slot's pool draws. A slot without an entry of its question
  has no storage key (`scene_entry_key()` returns null) - the phantom ledger key that the old
  `scene_storage_key()` returned for an empty or non-array target is gone.
- **Solved means the stored solve or the best mark.** `profile_service::entry_status()` decides
  solved/partial/none from the stored solve flag or best fraction; only legacy entries without
  either fall back to the question state. `complete` without full marks is answered, not solved.
  Summary, solved slots, group policy, prefetch, stash bridge and companions use it.
- **Submit holds one profile identity.** The profile id is fixed before the lock; under the lock the
  profile, the label and the scene are read again, and a deleted profile, a changed label or a
  changed scene ends the submit as `submitanswerchanged` without writing. The same id is unlocked.
- **Pending grants are planned under the lock and bound to their debt.** `record_pending()` plans
  under the profile lock and gives the pending grant an id; the retry task carries it, and a grant
  or a give-up note applies only to that exact debt.
- **Attribution needs evidence from the attempt.** The 2026121700 upgrade step re-checks every scene
  without a question of its own (and earlier guesses) against the attempt steps up to the time of
  the stored solve: exactly one question solved then (or, for an unsolved scene, answered then),
  else the scene stays unattributed with the reason (`later`, `nosolve`, `noattempt`, `ambiguous`,
  `notime`). Random slots included. Legacy tamed encounters are numbered in solve order.
  Both run as an adhoc task queued by the 2026121700 upgrade step (`task\attribute_scenes`), not in
  the upgrade: with the caches an upgrade disables, the question engine loads two or three
  questions and then only "missing type" questions, and every scene was kept apart for want of
  evidence (found on a copy of a real site: 55 of 68 scenes). The 2026121600 step no longer decides.
- **Group conflicts are not executable.** A question type, target or level conflict in a group is
  refused on save (by the slot that owns it) and stops the game (`prereq_groups_blocking`); it is no
  longer a warning that a silent rebuild would hide.

### Browser, CI and evidence (#5, #18, #15, #20)
- **Native fallback submits only the answered slot.** Only the slot's own `q<usage>:<slot>_-submit`
  button is used, and the other questions' fields are left out of the request, so no other slot
  gets a step. Without that button nothing is submitted and the typed answer stays
  (`status_nofallback`). Browser test with the real native submit, positive and negative.
- **Collaboration suite without retries.** Each Playwright worker plays as its own seeded student
  (`SMG_STUDENT_WORKERS`, `helpers.studentAccount()`); a duplicate attempt start is a failure with
  Moodle's error text, not a retry. `retries: 0`.
- **Logs in the job log only redacted, fail closed.** `.github/show-redacted.sh` shows a log or its
  tail only after `redact_artifacts.py` succeeded and its scan is clean; otherwise nothing of it.
  Used by all workflows and the Behat browser start; covered by the CI self-test with synthetic
  markers, a leaking secret and a broken redactor.
- Moodle 5.0 (MariaDB) with the STACK Math Editor: representative browser case (check, feedback,
  failed save, reload/resume, the three modes' level boundary, native fallback), Chromium and Firefox.

### Companions (#30)
- **Encounters by acquisition.** One scene is one encounter whatever its question; the order is the
  recorded taming order (`tameseq`), not slot or clock; legacy entries are flagged.
- **Limits 5 and 7 fit the stage.** Companions are sized by the design's limit so that the limit
  always fits in the left half of the stage, in their own proportions (wide machines at limit 7 ran
  off the stage). Browser-checked wide and at 360 px with reduced motion, two elements each, no
  timer pile-up.
- **Narrative per language.** A scene may hold `{"en": [...], "de": [...]}`; shown in the user's
  language, its parent, English, or the first given. The Studio edits the editor's language and
  keeps the others. The industry fixture speaks German and English.

## 2026121600

Re-audit of 15 December 2026 on `2d87a383` (open: #5, #9, #14-#16, #18, #20-#24, #27-#30).

### CI, freeze and safe artefacts (#18, #28)
- **Stale files / PHPUnit red on `2d87a383`.** `tests/playwright/e2e-artifacts/.last-run.json` was
  declared removed but still committed (the ZIP adoption added files and never deleted one). The
  deletion is now in the index (`git rm`); the CI also refuses any tracked file that `.gitignore`
  excludes (`git ls-files -ci --exclude-standard`), against the tracked tree. `.gitignore`'s `ci/`
  rule is anchored to the root (`/ci/`): it hid `tests/ci/`. Four placeholder unit tests that only
  skipped are removed (declared in `db/removed_files.txt`); the "block absent" cases switch the
  block off instead of skipping, as an administrator does.
- **Checkout HTTP 403 (exit 128).** Every clone in the browser and load workflows goes through
  `.github/git-clone-retry.sh`: at most three tries for a refused or cut-off anonymous clone
  (403/429/5xx, reset, early EOF), immediately red for anything else; no credentials; a sibling's
  default branch only when the requested branch does not exist, and then announced; the SHA of
  every clone is logged. Self-test: `tests/ci/ci_tools_test.sh` (also a CI step).
- **E2E games red on editor-on cells.** The workflow installed no STACK Math Editor by default, so
  the runtime matrix's editor-on cells could not find one. It now installs release 1.3 (`main`) by
  default; without the editor those cells fail with a clear message instead of passing.
- **Safe artefacts.** `.github/redact_artifacts.py` removes session cookies, sesskeys, login
  tokens, web service tokens, passwords and Authorization headers from traces (including their
  request bodies), reports, results and server logs, then scans everything again - zips and gz
  included - and refuses the upload if anything, or the job's own token, is left. Server log
  output in the job log goes through the same redaction; a missing server log is reported as such.

- **Docker Hub refused every container pull (CI run on `e7ddbeb7`, 16.12.2026).** All jobs with a
  database died in "Initialize containers" with `docker pull postgres:16 -> unauthorized: incorrect
  username or password` before their first step; no test ran. GitHub service containers pull from
  Docker Hub only, once. Each job now starts its database in a step, `.github/start-db.sh`, from the
  first registry that serves the official image: `mirror.gcr.io`, then `public.ecr.aws`, then Docker
  Hub, two tries each, the image used logged with its digest, ready-checked before Moodle installs.
  Behat drives the runner's own Chrome through its chromedriver (`.github/start-behat-browser.sh`)
  instead of a Selenium container from Docker Hub. Both covered by the CI self-test.
- **Moodle 5.2 deprecations in tests.** `course_delete_module()` and `duplicate_module()` are
  deprecated in 5.2 (MDL-86856) and raised notices on the MOODLE_502_STABLE cell; tests use the
  course format actions there (`local_stackmathgame\tests\course_actions`).

### Group, identity and grant contract (#9, #21, #22, #24)
- **#9 Node budget.** An alternatives node pays by its own card and `pick` positions: the worth of its
  `pick` best variants (full, or half for partial credit), minus what its members were paid
  (`paid` per scene). No reward for switching variant, partial credit counts once, solving after
  partial credit pays the remainder, repeats pay nothing; a regrouped page brings its members'
  payments along. The summary counts a node once. Its lock is named by the members' questions.
- **#9 Validation.** Group settings that normalisation would hide are reported on the flow page and
  in the prerequisite panel: unknown mode, group of one, a later question's own group setting (after
  a regroup), a pick larger than the page, non-STACK members, groups across levels, branches to a
  variant. The flow list draws each group as one unit with its label.
- **#22 AK04.** Entries without their question are attributed to nobody. Upgrade step 2026121600
  decides them - and the entries the 2026121500 step had guessed - from the player's own attempts:
  proven entries get, keep or are corrected to their question; unproven ones (no attempt, ambiguous)
  are kept apart under `unattributed`, uncounted. Scores and XP are never changed; idempotent.
- **#22 AK05.** An answer reads, decides and writes its scenes under the profile lock (scene/node
  lock first, then the profile); bridges run after it. Random slots count only draws from their
  pool; a question used twice is told apart by slot; a new version is the same scene.
- **#24.** A grant is decided again under the profile lock, from the row and the quiz as they are
  then (layout caches dropped): a reset, a replaced question, a deleted profile or a changed reward
  in between pays nothing and is logged. The owed local reward is bound to its inventory key. A grant
  paid by the retry task fires `stash_item_granted` once, like one paid at once; a given-up grant is
  noted only while it is still owed.
- **Races between real processes.** `tests/race/race_runner.php` interleaves two CLI processes
  deterministically (`race_barrier`, inert outside that runner): answer/answer after a reorder,
  answer/ledger, answer/reset, grant/reset, grant/replace, grant/privacy deletion, two scenes with
  one item, two variants of a node. Run against `2d87a383` with only the pause points added, the
  first five reproduce lost solves, a lost ledger and a second payment, resurrected progress and
  paid ghost grants.

### Runtime (#5, #15, #16, #20)
- New browser cases: closing the tab saved and unsaved (#16), the question's DOM before/after/reload
  (#15), one answer correlated from the visible input to the result after finishing, and each
  request after an answer failing on its own (#5), slow optional requests, and a level boundary
  reached by solving the quest in all three modes (#20). Real browser zoom (Chromium zoom API through
  a test-only extension) and the browsers' own font size settings, answered by keyboard (#20).
- Fixed: on a page with several questions (a quest) the STACK Math Editor rewrote the fields of the
  hidden, already solved stages when one stage was checked (`2* x` became `2x`), and Moodle's own
  quiz navigation then saved them, so a solved stage fell back to "Not complete". The engine now
  restores the fields of every question not presented to their last value before each check and
  before the page is submitted (#5, #15).
- Fixed: the RPG hid the page header only once the scene was ready, so the page moved up by the
  header's height afterwards (CLS up to 0.48 on a phone). Hidden from the first paint now (#20).
- Fixed: the STACK Math Editor loads its library outside Moodle's pending-script tracking; on a slow
  start its toolbar arrived after the game was shown and pushed the scene down. The frame now lifts
  once the editor's surface is in the question (where the editor is active for it) and the page has
  kept its height for 300 ms, at most 3 s (#20). The whole start is announced as a pending page
  script until then, so nothing that waits for an idle page acts on the hidden one.
- Fixed: on Moodle 5.x at phone width the quiz's "Back" bar made the attempt page scroll sideways
  by 4px; clipped on game pages. The exit game reserves its guide's height before the image loads
  (#20).

### Machine friends (#30, L30a)
- Tamed encounters, their order, the companions walking with the hero and the hero's stage are
  decided on the server from the scenes' identity (`companion_service`) and drawn by the RPG. The
  machine an encounter showed is fixed when it is tamed, its order in milliseconds; a reorder keeps
  both. Eight encounters in the browser regression, limits 3/5/7 in unit and Jest tests.

## 2026121500

Re-audit of 15 December 2026 on `8d69cf65` (open: #4, #5, #9, #14-#16, #18-#24, #27-#30).

### CI and test infrastructure (#18, #19, #28)
- **Grunt stale on CI (16 files).** The builds were made with `npm install`, which resolves newer
  Babel and Terser than Moodle's `npm-shrinkwrap.json`; CI installs with `npm ci` and produced
  other bytes for the same source - `.min.js` and `.map` alike. All AMD builds (root and the three
  modes) are rebuilt with the pinned toolchain; a second clean rebuild is byte-identical, js and
  maps. `tools/check_amd_fresh.sh` says how to build. `tests/playwright/e2e-artifacts/.last-run.json`
  (test output, versioned by mistake) is removed (`db/removed_files.txt`, `.gitignore`).
- **Collaboration suite hung at every attempt start.** `ubuntu-latest` moved to Ubuntu 26.04, whose
  Maxima 5.49.0 is built on GCL 2.7.1: STACK's CAS call from Moodle spins at full CPU instead of
  answering, so `/mod/quiz/startattempt.php` never returned (reproduced locally with the very same
  package; STACK's own healthcheck still reports "CAS OK"). The four browser/load workflows are
  pinned to `ubuntu-24.04` like the moodle-plugin-ci jobs, and `.github/check-maxima.sh` fails a run
  at once on a GCL 2.7 build. The attempt-start helper no longer races a snapshot of the page: it
  waits for the attempt page or Moodle's dialog and, if neither comes, names the request the
  browser is still waiting for. Failure runs show unanswered server requests and running CAS
  processes; the installed sibling plugins are logged with branch and SHA.
- **k6 race in CI (#19).** The workflow passed neither `VERIFYTOKEN` nor `FIELDPREFIX`, so the race
  stopped in its setup. `tests/load/run_capacity_race.sh` is now the single entry point for CI and
  local runs (all seed values, tokens masked, k6's exit status unchanged); a negative run with an
  unreadable final profile (`FAULT=teardown-profile`) must fail.

### Scene identity, rewards and grants (#9, #21, #22, #23, #24)
- **#22** A scene is the question it was earned for (question bank entry), not a slot number:
  progress follows a reordered question, a replaced question starts afresh, removed questions and
  deleted activities no longer count (solves, rewards, quest stages, HUD, summary). An attempt keeps
  its own layout; its answers progress the scene of the question it holds. Scene entries are
  written whole, never merged into another question's entry. Upgrade step 2026121500 records the
  question for entries written before (`progressjson.migrations`: `backfill_scene_qbe`).
- **#9** An alternatives page is one node: it pays `pick` solves in total across attempts; a retry
  that hands out another alternative lets the player on but pays nothing. Its alternatives share
  one reward lock, and the way on comes from the node's card, not from the alternative drawn.
- **#24** The stash grant has a stable identity (profile, activity, question, item). Locks in a fixed
  order - grant, item, profile - are held until the transaction commits; errors roll back
  explicitly. Before paying, the scene is checked again: an owed grant after a reset, a replaced or
  removed question or a changed reward is refused and logged (`grant_refused`) instead of paid. The
  owed note and the retry task are written in one transaction. A grant requested inside a caller's
  transaction is deferred to the retry task.
- **#23** A disabled block_stash (Manage blocks) switches the integration off: rewards go to the game's
  own inventory, as without the block. Privacy deletion also removes queued grant retries.

### Privacy and read/write boundary (#27)
- The privacy export writes the game log in parts of 500 events: peak memory stays at 2.5 MiB for
  50 000 events (was 162 MiB). `tests/security/get_guard.php` proves over HTTP that GET - even with a
  valid session key - changes no game table, with a POST as positive control.

### Lifecycle (#29)
- Backup and restore with user data: the copy has its own ids throughout, players' progress does not
  travel into it, and reset or deletion of the copy leave the original untouched (unit test).

### Browser tests (#4, #14, #20)
- Each mode's assets are asserted positively from its own package, on the first visit and after a
  reload (RPG stage, Exit guide, Mentor avatar); the Design Studio shows bundled and imported
  previews from their own files and the placeholder where a package has none.
- The runtime matrix runs every cell by default, uses real browser zoom (viewport and device pixel
  ratio, not CSS zoom), a touch phone, and asserts no sideways scrolling, the mode's surface within
  the first screen and the input surface (editor or STACK field). Two composition faults it found are
  fixed: the RPG question scrolls inside its parchment instead of pushing the stage off the first
  screen, and the mentor stays at the bottom of the window while a long question scrolls.

### Runtime (#15, #16)
- **Firefox, editor on, equivalence chain:** after a check the editor rows were gone and the bare
  field stayed. The STACK Math Editor does not re-initialise a replaced question (stackmatheditor#100);
  the engine's safety net - reload when nothing is lost - decided while the check was still running,
  when the old, still enhanced question part was on the page, and ended. It now decides only after
  the check. The Firefox journeys with the editor on (chain, wrong first line, 390 px, 200 %,
  multi-field) pass.

### Quality (#28)
- All 101 PHPUnit deprecations on PHPUnit 11.5 are metadata in doc-comments (`@covers`,
  `@coversNothing`, `@dataProvider`, `@runInSeparateProcess`), kept while Moodle 4.5 (PHPUnit 9.6, no
  attributes) is supported.

## 2026090258

Re-audit of 14 December 2026 on `d909bd54` (issues #1, #3-#5, #7-#9, #13-#16, #18-#30).

### CI on d909bd54
- `classes/game/mechanic_registry.php` removed (declared in `db/removed_files.txt`); PHPCS blank
  line in `prefetch_next_node.php`; the bootstrap promise resolves to "ready" (ESLint
  `promise/always-return`); trailing blank line in `flow_editor.feature`; the two save services
  share one parameter definition (phpcpd clone); Jest lockfile updated (`cross-spawn` 7.1.2,
  `ws` 8.23.2: no high/critical finding left, 18 moderate in Jest 29's `glob` chain, dev-only).
- Moodle 5.0/5.2: a restored or duplicated quiz lost its direction cards (the question mapping of
  a restore can point at copies the restored slots do not use); cards are now bound to the
  restored slots before the map is synchronised. A damaged design-package entry no longer raises
  a PHP warning on PHP 8.4. `process_finish()` is replaced by `process_submit()` where available.
- Behat: switching the game off is tested in a real browser (an advcheckbox cannot be unticked by
  the browserless driver) and checks that neither the early frame nor a started game remains. The
  navigation and quest scenarios answer all four parts of STACK's `test3` question (they answered
  one and relied on the multi-part defect below).

### Rewards and authoritative state
- **#5/#19/#24 (defect found by the new k6 oracle)** A multi-part STACK question counted as solved
  when the last graded part was right: one right part of four paid the full reward and opened the
  next scene. The mark is now the weighted sum of every part's latest raw mark. A scene pays its
  reward once in total: partial credit first and the full mark later pays the remainder.
- **#21** Empty strings and lists are refused as client state; the stored client namespace is
  capped across patches (32 entries, 4 KB), checked under the profile lock. Every path that stores
  or pays - submit, fragment, the save services, profile creation, prefetch logging, shortcodes -
  requires a game that is switched on *and* playable (`quiz_configurator::is_running()`); shortcodes
  never create profiles or configurations.
- **#22** Migration: old quiz-less entries are attributed only with a single candidate quiz; the
  "last quiz played" guess is gone, and upgrade 2026090258 withdraws entries the earlier step
  guessed (kept under `legacyslots`, traced in `progressjson.migrations`). Reset/delete changes
  progress with a read-modify-write under the profile lock (a parallel submit on another quiz is
  no longer overwritten - 196 of 500 scenes were lost before, 0 now). Concurrent first requests
  create exactly one profile. A scene remembers the question it was earned for (`qbe`): after a
  reorder or replacement, the slot starts afresh.
- **#24** Stash grants are once-only per scene with a ledger in the profile written in the same
  transaction as the grant; a failed grant is owed and retried by the ad-hoc task
  `retry_stash_grant` (5 tries); concurrent grants of one item are serialised; a foreign or
  deleted item is refused, not replaced by a local item.
- **#19** The k6 oracle accepts only finite whole numbers, reads `null`/empty as unreadable, checks
  the fixture is fresh, and requires every scene to be graded with the full mark by Moodle's own
  quiz API (separate token). Negative runs exit 107.

### Read/write boundary and lifecycle
- **#27** Read paths compute the question map (`question_map_service::view()`) instead of writing
  it; the stored map is written by the explicit synchronisation, saving a card, quiz structure
  events (slot created/deleted/moved/version, page breaks) and the answer submission.
- **#9** A quiz with several section headings lost the slots of its first level (reference bug in
  `flow_service::get_structure()`); the RPG arrow names the next level; group and level shown as
  the page opens.
- **#20** A slow but successful start no longer flashes the native question: once the engine
  runs it takes the early frame over from the stylesheet's 8-second reveal
  (`smg-game-booting`) and keeps its own limit (30 s); past it, it gives way to the standard view
  once, and a mode arriving later does not take the page back.
- **#1** The flow overview numbered quiz pages from 0; it now shows them as the quiz editor does.

### Authoring and data protection
- **#26** The leaderboard shows a label only where the course plays it, and counts only the groups
  of the activity's grouping.
- **#8** Label-creation rights withdrawn by the 2026090253 upgrade are recorded and listed on the
  plugin's settings page, so a deliberate grant can be given again.
- **#25** Package entries are read as bounded streams that stop one byte past the declared size;
  the encounters and sprite strips of a design survive Studio export and re-import byte for byte.

### New: machine friends (#30)
- Declarative encounters in a design's `mechanics.json`: machines with roles and sprite
  sequences (idle, action, reaction, tamed, companion), hero states, companion limit 3/5/7, gear
  stages and worlds; validated on import (`encounter_schema`). The RPG mode shows the scene's
  machine, tames it on the server-confirmed first solve, lets the last n tamed encounters follow
  the hero, changes the hero's stage and the world per level. A synthetic placeholder design
  (`tests/fixtures/designs/rpg_industry`) carries the structure; the commissioned artwork is
  imported through the Studio.

## 2026090257

Folgeaudit of 2 November and the re-audit against the review checklists of 3 November 2026
(issues #1-#9, #13-#16, #18-#29). Versions 2026090253-2026090256 were never released separately.

### Security and integrity
- **#21** The progress endpoints no longer accept rewards: score/XP/currency deltas must be 0,
  only the browser's own event types are logged, and JSON patches are checked strictly (flat
  object, at most 16 plain values, lowercase keys, no server-owned names, 2 KB). Accepted state is
  kept under `client`. Writing endpoints refuse an activity whose game is off; reading one creates
  neither a configuration nor a profile; `submit_answer` and `get_question_fragment` refuse a game
  that is off (`attempt_guard`).
- **#22** Scenes are kept per activity (`progressjson.activities.<cmid>.slots`); the HUD cache,
  guards, navigation, first-solve and rewards use that identity. Every profile write takes a
  profile-wide lock. Upgrade step 2026090254 attributes old entries by evidence and records each
  decision in `progressjson.migrations`; unattributed entries are kept under `legacyslots`.
- **#24** The stash and XP bridges act on `firstsolve` only; a stash item must belong to the
  quiz's course stash, checked when the card is saved and again when the item is granted. The
  local inventory key names the quiz.
- **#26** `[smgleaderboard]` needs a logged-in, non-guest viewer with the new capability
  `local/stackmathgame:viewleaderboard` on a course page, lists only course participants (own
  groups under separate groups) unless the site setting `leaderboardscope` says otherwise, and
  reads names in one query.
- **#2** The outcome precedence is mark first, `complete` only for an answered, unmarked question.
- **#6** One shared guard (`attempt_guard`) for the submit and fragment endpoints.
- **#8** Editing teachers no longer create site-wide labels by default; upgrade 2026090253
  withdraws the old default and reports deliberate grants.

### Privacy and lifecycle
- **#23** The privacy provider exports every stored profile field, dependent rows, the log with
  payload and authorship; lists log-only users; deletes dependent rows; anonymises authorship of
  shared material. New scheduled task "Remove old game log entries" with the setting
  `eventlogretentiondays`.
- **#29** Backup, restore, import and duplication of an activity's game (settings, cards, stash
  mappings; label by idnumber/name, design by slug). Deleting an activity or course removes what
  it owns; a course reset that deletes quiz attempts clears the scene progress of its quizzes.
- **#25** Design packages: the studio export carries the artwork, thumbnail and sprite geometry
  (schema 2) and re-imports byte-identically; a replacement is one transaction and keeps the
  previous artwork referenced, so a failure leaves the design as it was; sizes, entry count and
  JSON depth are limited before anything is inflated, checksums are verified, messages localised.

### Runtime and authoring
- **#20** The attempt page starts in the mode's frame (`styles.css`, server-set body state) and
  never shows the native question area first; failure or a missing script falls back to the
  standard view.
- **#1** When the quiz is reorganised, a direction card stays with its question (by question bank
  entry); jump targets move with their questions; new questions get the default card.
- **#14** Design search beyond the first 50, an explicit "no design" for drafts.
- **#27** Card lookups read one row; the map is synchronised once per request; the page layout is
  read in one query; the studio gallery is paginated; flow synchronisation and bulk apply accept
  POST only.

### Quality
- **#28** The unused legacy runtime (`bootstrap`, `app`, `api_client`, `navigation_controller`,
  `state_store`, `event_bus`, `ui_renderer`, `question_controller`) and `mechanic_registry` are
  removed (listed in `db/removed_files.txt`). History-style comments rewritten as invariants. Jest
  dependencies pinned by a checked-in lockfile, installed with `npm ci`, audited with
  `--audit-level=high`. `static_checks_test` enforces boilerplate, EN/DE parity, AMD source/build
  pairs and removed files. German language files for the three modes.
- **#19** The race oracle fails on no award, over-award, an unreadable profile and an invalid
  expected value (`tests/load/race_oracle.js`, Jest-tested); the race can spread over several
  scenes (`NODES`).
- The "No preview" placeholder of the design picker met only 4.42:1 contrast; it now meets AA.
- The journey helper finds a design beyond the first 50 by searching, as a teacher does.
- New browser specs: `early-frame`, `design-switch`, `quest-through`, `answer-matrix`,
  `hud-state`, `outcome-complete`, `game-settings-ui`. New Behat: `game_activation.feature`,
  rebuild round trip in `flow_editor.feature`.

## 2026090252

CI (issue #18) and the browser journeys for all three games.

### Fixed
- Code checker: `tests/playwright/e2e/support/smg-e2e.php` changed global state before including
  `config.php` and had two badly formatted control structures and an overlong line.
- The collaboration suite (`playwright.config.js`) also discovered the UI journeys in `e2e/`,
  which need their own seed, and failed for a missing participant. It now ignores `e2e/`.
- The asset test waited for a visible `.que`, which the RPG hides on purpose; it passed only on
  the retry. It now waits for the game's own surface.
- Two further retry-only passes in the collaboration suite: `loginAs()` did not wait for the
  login to arrive, so the next page opened without a session; the accessibility check ran while
  core's autocomplete was still initialising. Both now wait.
- RPG: on a phone the question panel covered Boost's "Open block drawer" button, so the quiz
  navigation could not be opened. The panel now sits below Boost's drawer toggles and the stage
  keeps its figures in its own stacking context. Found by the 390 px journey.

### Changed
- The UI journey covers all three games: RPG, Exit Game and Digital Mentor
  (`e2e/game-full-ui.spec.js`, replacing `rpg-full-ui.spec.js`; `SMG_GAMES` picks the games).
  Every teacher and participant action goes through the interface from the page the journey is
  on - question bank import, adding the quiz from the course page, the quiz's "Questions" and
  "More → Game settings", the game flow and its direction cards, the Game Design Studio, opening
  and starting the quiz, Moodle's quiz navigation. No address is typed into the browser for any
  of them.
- Signing in, switching user and opening the course are system functions
  (`e2e/support/system.js`) and no longer driven through the login form; `e2e/support/auth.js` is
  gone. `rpg-verified-play.spec.js` follows the same rule.
- `.github/e2e-seed.php` creates one course per game and switches Moodle's guided tours off.

## 2026090251

Re-audit of 2 November 2026 (findings N01, N03-N09) and the red CI run.

### Security
- Session keys are no longer stored (N01). The browser no longer sends its session key among the
  answers, the server drops one that is sent anyway, and the event log keeps a positive list of
  diagnostic fields only: the question's own response fields (with STACK's validation echoes) and
  the sequence check, keyed by name. The request itself stays protected by `require_sesskey()`.
  An upgrade step removes the session keys already logged: the old payloads lost their field
  names, so every value of exactly the session-key shape (ten characters `[A-Za-z0-9]`) is removed
  from logged answer lists; named shapes lose their `sesskey` entry. Rewritten rows carry
  `sesskeyredacted: 1`. A genuine answer of that exact shape is removed as well; the authoritative
  copy of every answer is the question attempt step.
- The question fragment endpoint serves running attempts only (N08). A finished attempt is refused
  (`attemptalreadyclosed`) - review is Moodle's review page, which applies the review options - and
  so is a slot the player was not given (a hidden alternative, a future quest stage).
- Game settings (N05): the service checks `local/stackmathgame:configurequiz` itself and refuses a
  context that is not the activity's.

### Fixed
- Teachers on a fresh site could not save the game settings (N05, the two failing Behat
  scenarios): the default label was only ever created lazily by the first configuration write,
  and since opening the settings page writes nothing, a teacher - who may select but not create
  labels - had no label to choose. The installer now creates it, and an upgrade step adds it to
  existing sites.
- Game settings (N05): an unchanged label is checked again (archived or deleted since -> field
  error); keep, clear and invalid design values are told apart (absent keeps, `0` clears a draft,
  negative or garbled is an error); the first save stores exactly the submitted values instead of
  the defaults `ensure_default()` added; the retry after a lost race validates again; designs for
  the picker are loaded bounded (50, plus the current one).
- Navigation (N06): a rule the author configured for a wrong answer (jump to a help scene, early
  end) is carried out; the default still keeps the player on the scene. Future quest stages are
  no longer playable or writable. A finished group is left past its page instead of landing on an
  alternative never offered. The server's presented slot is used at first render, on reload and
  after a stage change; navigation URLs carry it as `smgslot`, honoured only when playable.
- Check flow (N03): when both question refreshes fail, the question, the last input and a status
  message stay; a rendering error in a mode never resubmits; the native fallback without a native
  submit button keeps the answer instead of reloading the page; failing profile, narrative or
  prefetch requests no longer stop the game from starting.
- Unsaved changes (N04): the form is marked clean only when every answer field on the page holds
  what the server holds - per field, not the whole form after one slot's answer. Edits made while a
  check runs survive the refresh and stay unsaved. The re-initialisation reload for editors that
  do not follow replaced content waits for the editor, never runs while a check is running or the
  page is being left, and never discards an unsaved value.
- RPG counters (N07): the cache is scoped by user and campaign, server state wins over a higher
  cached value, and other players' entries are dropped from the tab.
- STACK's instant validation after a check (found by the browser journey, N09): the fragment now
  returns the question's own JavaScript, the engine runs it before the mode moves the fields, and
  stale duplicate ids of the moved fields are dropped first. Without this every answer after the
  first check needed a second check. On page load the engine also waits for the question types'
  scripts before the mode rearranges the question.
- ESLint (CI red): three warnings in `game_engine.js` (promise nesting, unreturned promise).

### Added
- A status line next to the check control (`status_*` strings): saving, saved, not saved, saved
  but not refreshed, no fallback, editor lost, changed during the check.
- Tests: Jest for the engine (failure injection, per-field dirty state, two slots, delayed
  requests, editor on/off, presented slot) and for the RPG counter cache; PHPUnit for the fragment
  endpoint, the event log payload, the upgrade clean-up, the settings service, wrong-answer rules,
  quest stages and the presented slot; Behat: the three former `@smg_navtiming` scenarios run again
  (they pressed "Check answer" before STACK had validated the input), plus a wrong-answer help path
  and `page_groups.feature` (three-stage quest with reload, URL manipulation, alternatives).
- `tests/playwright/e2e/rpg-verified-play.spec.js` with `support/smg-e2e.php` and `support/play.js`:
  the RPG played by keyboard in MathQuill (editor on) and in STACK's own fields (editor off), wrong
  then right, back and forward, reload, a four-line equivalence chain and the omitted first line,
  a real attempt finish, every result compared with the stored question attempt steps; narrow
  viewport and 200 % zoom. `rpg-full-ui.spec.js` answers through the visible field, checks once as
  STACK's configuration requires, finishes the attempt for real and compares the stored answers.

### Changed
- CI: the `@smg_navtiming` exclusion is gone from both Behat runs.

## 2026090250

### Fixed
- Behat: the branch-navigation scenarios pressed STACK's own "Check" button, which the game
  hides, instead of the game's "Check answer" button.
- "Game settings" was missing from the quiz's "More" menu (#13). The navigation callback read the
  activity from `$PAGE->cm`, which is still empty while the secondary navigation is built.
- Game settings (#14): a new label name typed while a label was selected was dropped although
  the page reported success. The typed name now wins; a name matching an active label joins it,
  one matching an archived label is refused. Names and display names are length-checked, label
  and configuration are saved in one transaction, and activation is checked against the
  submitted design. A draft can be saved without a design. Opening or cancelling the page writes
  nothing; contradictory `cmid`/`quizid` parameters are refused instead of falling back to the
  quizid, and the page no longer deletes anything. Design previews resolve like the runtime.
- Fresh installations lacked the unique index on the configuration's `cmid` (upgraded sites had
  it); duplicates are reduced to the latest row before the index is added.
- RPG (#15): question, inputs with or without an editor, validation, the check button and
  Moodle's outcome now stay together in the panel. In the scene they were clipped and the
  feedback was hidden. Navigation arrows carry visible captions and say why they are locked;
  locked controls stay reachable by keyboard. Artwork that fails to load is reported.
- Leaving a scene after a saved answer opened the browser's "leave page?" dialog (#16). The quiz
  form is marked clean once the answer is stored and the question shows the stored state;
  unsaved edits remain protected. A second click while a check is running is ignored; a failing
  follow-up request no longer blocks the way on; the native fallback submits the form instead of
  reloading it.

### Changed
- CI (#12): the release gate and the version-lockstep job are gone; `ci-complete` summarises the
  test jobs only.

### Added
- Label selector backed by a server-side search (`local_stackmathgame_search_labels`).

## 2026090248

### Fixed
- The question fragment endpoint never returned a fragment: it called a method that does not
  exist, passed render_question() its arguments in the wrong order, and fell back to an API Moodle
  reserves for unit tests. After every check the engine therefore reloaded the whole page instead
  of swapping the question. It now swaps only the question.
- RPG: the hidden textarea MathQuill uses to capture keystrokes was moved out of the editor into
  the scene, which lost the last character of an answer. Only STACK's own named fields move.
- Tutor and exit game: a scene solved on an earlier visit, or before a reload, offered no way on.
- The reported input names included STACK's language stamp (step_lang).

### Added
- With a maths editor that does not attach to replaced content (STACK Math Editor 1.2.2), the
  page reloads after a check so the editor initialises again.
- E2E workflow input `stackmatheditor` to run the journey with the editor installed.

## 2026090247

### Added
- Chapter landmarks in the quiz navigation for every mode: a house on the starting scene, a skull
  on a boss, a chequered flag on "Finish attempt". Font Awesome Free from Moodle core.
- Compatibility with the STACK Math Editor in every mode (see README, "Maths input editors").
- A warning on the game settings page when MathJax is loaded from an external server.
- Design packages with artwork are imported through the Game Design Studio.

### Changed
- All user-facing labels in the engine and the modes come from the language pack (en, de).
- RPG: the elf steps aside when a tall validation would cover him; validation ends above the
  arrows; the panel width no longer depends on the scene's.
- Digital Mentoring (wisewizzard) mode rebuilt after the original's layout; the operator keyboard
  is gone, the STACK Math Editor replaces it.

### Fixed
- The engine used game_core without declaring it as a dependency.
- Formulas in a question swapped in after a check stayed as raw TeX.

## Unreleased

### Added

* A game flow authoring page (issue #1): `flow.php` lists every quiz slot beside its direction
  card, `flow_service` reads and writes them through `slot_config_schema`, and the per-slot form
  covers scene type, narrative, all four branch outcomes, rewards and display flags. Includes a
  bulk apply that only touches the fields that were filled in, and an analysis that reports
  unreachable slots and dead ends.

* Full development and CI infrastructure adopted from `moodle-plugintemplate`: dev and main
  pipelines, Playwright browser journeys, k6 and JMeter load plans, makefile quality gates,
  coverage floor, release-artefact and stale-file gates.
* `docs/ENTWICKLUNGSUMGEBUNG.md` with the environment setup and the session prompts.

### Changed

* CI: every `moodle-plugin-ci` check command now passes the `plugin` argument. Version 4 requires
  it and `install` does not export it, so `codechecker`, `phpdoc`, `savepoints`, `validate`,
  `mustache`, `grunt`, `phpunit` and `behat` aborted before checking anything.
* CI: the development pipeline pins `qbehaviour_stackmathgame` to `main`; that repository has no
  `development` branch and `add-plugin` fails hard on a missing ref.
* All line endings normalised to LF, with an `eol=lf` policy in `.gitattributes`. CRLF made
  PHPCS report 291 errors across 68 files.
* PHPUnit test classes moved from the `local_stackmathgame\tests\unit` namespace to
  `local_stackmathgame\unit`, which is what `moodle.PHPUnit.TestCaseNames` expects for files in
  `tests/unit/`.
* The duplicated question-map upgrade block was extracted into
  `db/upgradelib.php::local_stackmathgame_upgrade_questionmap_cmid()`.
* `ui_renderer.render()` split into `statusText()`, `renderProfile()` and `renderNarrative()`;
  the promise chain in `game_engine.handleGameCheck()` flattened. Both were ESLint failures under
  `--max-lint-warnings 0`.
* Language packs gained the nine missing capability strings.

* CI now installs the real dependency set (`qtype_stack`, `qbehaviour_adaptivemultipart`,
  `qbehaviour_stackmathgame`, `filter_shortcodes`) plus the optional `block_xp` / `block_stash`
  integrations, so the bridges are exercised rather than skipped.
* CI runs Grunt and Mustache. The template assumed a PHP-only plugin; this one ships AMD
  modules in `amd/src/` and in every `mode/*/amd/src/`.
* The version lockstep gate now checks the bundled mode subplugins unconditionally and
  `qbehaviour_stackmathgame` only on a tag.

* Prerequisite validation per activity (issue #3): a `prerequisite_checker` service, a panel on
  the game settings page, form validation that refuses to enable an unplayable game, and a guard
  in the asset-injection hook.

* Branch navigation is now resolved on the server for every mode (issue #2): a
  `navigation_resolver` service, a `navigation` block on the submit and prefetch responses, and
  shared `navigationFrom` / `applyNavigation` helpers in `game_core`.

* Design assets now reach the game runtime (issue #4): `runtimeassets` is a structured field on
  the design export, `game_core.assetUrl()` addresses assets by manifest key, and the RPG and
  ExitGames modes render the sprites their packages declare.

### Fixed

* `theme_manager::asset_base_url()` accepted a design slug and ignored it, returning the generic
  shared directory for every design alike.
* `game_engine.js` read `runtimejson` from the quiz config instead of from the design, one level
  too high, so the runtime was always an empty object.
* `stackmathgamemode_wisewizzard` built an asset path by appending a filename to a base URL.

* `prefetch_next_node` never called `branch_resolver` at all: it returned the next unsolved slot
  in map order and ignored the branching configuration, so a prefetch and a submit could disagree
  about where the player was going.
* The three game modes only produced a navigation control for an explicit `slot` jump, leaving
  `linear` - the default every auto-created slot receives - and `end` with no way forward.
* Narrative text reached the DOM through `innerHTML` unescaped in all three game modes.

* `requiresbehaviour` was reset to `0` on every save of the quiz game settings, because the
  teacher form does not carry the field and the value was derived with `empty()`. It is now only
  written when a caller states a value.
* `behat_local_stackmathgame::i_navigate_to_smg_settings_for_quiz()` ignored its argument and
  read the cmid from the current page's DOM. It now resolves the quiz by name, and the context
  gained the standard `resolve_page_instance_url()` / `resolve_page_url()` methods.
* Both language files are now alphabetically ordered, as `moodle.Files.LangFilesOrdering`
  requires, and the German pack no longer misses the eight `stashmapping_*` strings.

### Removed

* `tests/behat/behat_local_stackmatheditor.php`, a Behat context belonging to a different
  plugin: it declared `@package local_stackmatheditor`, drove a MathQuill editor this plugin does
  not ship, and no feature file here referenced any of its fifteen steps.
* `amd/src/fantasy_quiz.js`, the standalone prototype module superseded by `game_engine`. Its
  HTML escaping was salvaged into `game_core`; its activity-aware endpoint dispatch already
  existed in `api_client`.
* `.github/workflows/moodle-ci.yml`, superseded by the dev and main pipelines. Its dependency
  knowledge — in particular that `qtype_stack` needs `qbehaviour_adaptivemultipart` — was
  carried over.

## 0.9.0

Scaffolding release: database schema, external API, AMD modules, hook registrations, privacy
provider, language packs, shortcodes, narrative renderer, Game Design Studio with ZIP
import/export, and the three bundled game mode subplugins.

moodle-local_stackmathgame
==========================

[![Moodle Plugin CI](https://github.com/ralferlebach/moodle-local_stackmathgame/actions/workflows/moodle-plugin-ci-main.yml/badge.svg?branch=main)](https://github.com/ralferlebach/moodle-local_stackmathgame/actions?query=workflow%3A%22Moodle+Plugin+CI+Main%22+branch%3Amain)

Turns an ordinary Moodle quiz built from STACK questions into a playable game: each quiz slot
becomes a scene with its own narrative, rewards and branching, and a game mode subplugin
renders it as an RPG, an escape game or a mentor-guided tutorial.


Requirements
------------

This plugin requires Moodle 4.5 or later and is tested on Moodle 4.5, 5.0, 5.2 and 5.3 (see "Moodle release
support").

Hard dependencies, all enforced through `version.php` with the oldest version that is tested:

* **qtype_stack** 4.15.0 (2026111800) — the question type this plugin is built around. It in turn
  requires `qbehaviour_adaptivemultipart` and further behaviours, and a reachable Maxima installation.
* **qbehaviour_stackmathgame** 0.5.1 (2026090229) — the question behaviour that makes the pageless
  answer flow possible. A quiz must actually be set to this behaviour, not merely have it installed.
* **filter_shortcodes** 1.2.0 (2026102000) — carries the `[smg…]` shortcodes used in narrative text.

Optional integrations, wired through silent-fail bridges: **block_xp** and **block_stash**. If
they are absent nothing breaks and no error is shown; if they are present, solving a scene can
award experience points and stash items.

Maths input editors
-------------------

The game works with the **STACK Math Editor** (`local_stackmatheditor`) in every mode. It is not
a dependency: without it students type into STACK's own fields, with it they use its visual
editor, and nothing needs to be configured either way.

The two plugins meet only at the interface the editor documents - the original STACK input and
its `stackmatheditor:*` events - never at its internal markup:

* **The game's check is a check.** It is a submit control named like STACK's own Check buttons,
  so the editor writes every visible editor into its original field and announces
  `stackmatheditor:beforecheck` before the game sends the answer. The native submission is
  suppressed; the answer is sent once, through the game.
* **Fields are never moved apart from their question.** The RPG shows the whole question - text,
  fields with whatever editor stands in front of them, validation, the check control and Moodle's
  feedback - together in its panel, exactly as STACK rendered it. Earlier releases moved the
  fields into the scene, which clipped editor toolbars and long equivalence chains (issue #15).
  An editor's internal elements - MathQuill captures keystrokes through a hidden textarea of its
  own - are never touched.
* **Leaving after a check does not warn - unless something is unsaved.** The game saves through
  a web service, so it tells Moodle's change checker what is true: the form is clean only when
  every answer field on the page holds what the server holds. Another question's edit, or an edit
  made while the check was running, keeps the warning. Such an edit also survives the refresh of
  the question; it is put back into the fresh question before an editor attaches to it.
* **Replaced questions are announced.** After every check the game swaps in a freshly rendered
  question, runs the question's own scripts (STACK's instant validation among them) and raises
  Moodle's filter event for it. Release 1.3 of the editor watches the page and attaches to the new
  question by itself.
* **Older editors are re-initialised.** Release 1.2.2 does not attach to replaced content. When a
  swap leaves a question without the editor it had for three seconds after the check, the game
  reloads the page so the editor initialises again - but only when nothing would be lost: never
  while a check runs, never while the page is being left, and never over an unsaved value (the
  player is told instead). With 1.3 this rarely happens.
* **The player sees what happened.** A status line next to the check says whether the answer is
  being saved, was saved, could not be saved, or was saved but the question could not be
  refreshed. A failed save keeps the answer in the field; it is never reloaded away.
* **Moods follow the field.** The tutor reacts to `input` events on the original field, which
  the editor raises for every change.

Checked against release 1.2.2 (`main`) and 1.3.0-dev (`development`). The browser journey can
also be run with the editor installed (workflow input `stackmatheditor`); it answers through the
editor's documented interface, which needs 1.3.

The same rules hold for any input surface that treats the original STACK field as its interface.



Motivation for this plugin
--------------------------

STACK questions are excellent at assessing mathematics and poor at motivating a student to
attempt the next one. The gap is not in the assessment, it is in everything around it: there is
no reason to continue, no consequence to a wrong answer beyond a lower mark, and no sense of
having got anywhere.

This plugin grew out of a standalone JavaScript prototype that solved that for one course by
wrapping a quiz in a fantasy narrative. The prototype worked but was unmaintainable — it
persisted game state by abusing a STACK `maxima-string` field, and it could not be configured
by anyone who was not willing to edit JavaScript. This plugin keeps the browser-side idea and
replaces every hack with a Moodle-native equivalent: real database tables, real web services,
real capabilities, and an authoring interface for teachers.


Installation
------------

Install the plugin like any other plugin to folder
`local/stackmathgame`

The three game modes ship inside this plugin as subplugins under `mode/` and need no separate
installation. `qtype_stack`, `qbehaviour_stackmathgame` and `filter_shortcodes` must be present
before the installation will complete.

See http://docs.moodle.org/en/Installing_plugins for details on installing Moodle plugins, and
`docs/OPERATION.md` for installing, upgrading, backing up and going back.


Usage & Settings
----------------

After installing the plugin, it does not do anything to Moodle yet. A game is enabled per quiz.

**As a teacher**, on a quiz built from STACK questions:

1. Set the quiz's question behaviour to **STACK Math Game**. Any other behaviour leaves the
   game inactive — the pageless answer flow depends on it.
2. Open **Game settings** from the quiz's settings navigation.
3. Enable the game, pick a **label** and pick a **design**.
4. Configure each slot's scene, narrative, rewards and branching.

The **label** is what ties progress together. Profiles, experience points and achievements are
stored per label rather than per quiz, so several quizzes sharing one label form a single
campaign in which a student's progress carries over.

The **design** is a visual and narrative package bound to one game mode. A teacher chooses one
from a thumbnail picker and nothing else — designs themselves are authored elsewhere.

**Site administration → Plugins → Local plugins → STACK Math Game** holds the site-wide
settings and the label registry.

**Game Design Studio** (`/local/stackmathgame/studio.php`, linked from the navbar) is where
designs are created, edited, imported and exported. This is deliberately separate from the quiz
settings: authoring a game — narratives, sprites, mechanics — is a different job from running
one, and mixing the two put decisions in front of teachers that they had no basis to make.


Capabilities
------------

This plugin introduces these additional capabilities:

* **local/stackmathgame:play** — play a game in a quiz attempt. Granted to students by default.
* **local/stackmathgame:configurequiz** — enable and configure the game on a quiz, including the
  per-slot scenes. Granted to editing teachers and managers by default.
* **local/stackmathgame:viewstudio** — open the Game Design Studio read-only.
* **local/stackmathgame:managethemes** — create, edit, import and export designs. Intended for
  the dedicated Game Designer role and for administrators.
* **local/stackmathgame:managelabels** — create new labels. A label groups progress across every
  quiz that uses it, so creating one adds to a site-wide namespace other courses share. That is a
  governance decision rather than a course setting, and editing teachers do not get it by default.
  *Selecting* an existing label needs only `configurequiz`, so a teacher can still set a quiz up
  without it. The installer creates the label `default` for exactly that reason.
* **local/stackmathgame:viewleaderboard** — see a leaderboard shortcode on a course page.
  Granted to students, teachers and managers by default; `RISK_PERSONAL`.

### Who may do what with labels

| Right | Capability | Manager | Editing teacher | Student |
|---|---|---|---|---|
| See and search the active labels | `configurequiz` | yes | yes | no |
| Assign an existing label to a quiz | `configurequiz` | yes | yes | no |
| Create a new label | `managelabels` | yes | no | no |
| Rename, deactivate or delete a label | - | not offered by the plugin; site administration only | | |

Every right is checked on the server, in the context of the quiz being configured - a form field
that is hidden or frozen is not a permission. The module context is deliberate although a label is
site-wide: the action happens while configuring one quiz, and checking it there lets a site grant
`managelabels` broadly (system or category) and still refuse it in a particular course or
activity with an ordinary override.

Changing a quiz's label moves the quiz into another progress space. Progress already earned stays
with the old label; it is neither moved nor merged.

**Upgrading from a release before 2026090224.** Those releases granted `managelabels` to editing
teachers by default, and Moodle keeps such grants when only the default changes. The upgrade to
2026090253 withdraws that old default - an ALLOW in the system context on roles of the
editingteacher archetype - and lists every other grant it leaves in place (other roles, or
overrides in a category, course or activity) in the upgrade log for review. A site that wants its
editing teachers to create labels grants it again, deliberately. The upgrade cannot tell the old
default from a grant a site had made on purpose on the same role, so what it withdrew is also
listed on the plugin's settings page (Site administration > Plugins > Local plugins > STACK Math
Game) until then.

Progress, rewards and what the browser may store
------------------------------------------------

Score, XP, currency and the solved/mark record of a scene are written **only by the server**,
after the question engine has marked an answer (`submit_answer`). The progress endpoints
`save_progress` / `save_activity_progress` store the browser's own presentation state and nothing
else: the four delta parameters must be 0, the event type must be `progress_saved` or
`frontend_progress_sync`, and each JSON patch must be a flat object of at most 16 plain values
with lowercase keys, none of them a name the server uses (`slots`, `solved`, `fraction`, `score`,
`xp`, ...). A patch that breaks a rule is refused whole; what is accepted is kept under `client`
in the profile, where nothing that decides navigation or rewards reads it. An activity whose
game is switched off is refused by every writing endpoint, and reading it creates neither a
configuration nor a profile.

A profile belongs to a label (a campaign shared by quizzes), but **each quiz keeps its own
scenes**: `progressjson.activities.<cmid>.slots.<slot>`. Slot 1 of one quiz and slot 1 of another
are two scenes; each pays its first-solve reward once. Every write to a profile takes a
profile-wide lock, so parallel answers to different scenes never drop each other's progress.
The optional stash and XP bridges act on the first solve of a scene only, and a stash reward
must be an item of the quiz's own course stash. The upgrade to 2026090254 moved old entries keyed
by bare slot number; how each profile was attributed is recorded in `progressjson.migrations`.

When the quiz is reorganised, a direction card stays with its question (its question bank
entry, so a new version keeps it), jump targets move with the questions they point at, and a
question new to the quiz gets the default card.

Privacy and retention
---------------------

The privacy provider exports every stored field of a profile (currencies, avatar, progress,
flags, statistics) with the rows that hang off it (inventory and the schema of planned features),
the game log with its payload, and the authorship of labels, designs and activity settings. It
lists users who only have log rows, deletes a user's dependent rows with their profile, and sets
authorship to empty rather than deleting shared labels, designs or settings. The game log is
removed after `eventlogretentiondays` days (default 365, 0 keeps it) by the scheduled task
"Remove old game log entries". The browser keeps a copy of the HUD counters in sessionStorage,
per user, label and quiz; the server's values always win.

Leaderboards
------------

`[smgleaderboard]` shows names and scores only to a logged-in, non-guest viewer with
`local/stackmathgame:viewleaderboard` on a page inside a course. By default (setting
**Leaderboard scope = Course**) it lists only players enrolled in that course - and, under
separate groups, only the viewer's own groups. The **Campaign** scope lists every player of the
label across courses; it is a site decision, not a shortcode argument. A refused viewer gets
no output at all.

Course lifecycle
----------------

Backup, restore, import and duplication carry an activity's game settings, its direction cards
and its stash mappings; the label is matched on the target site by idnumber, then name, and only
created when missing; a design missing on the target site restores the game switched off with
the default design; stash items are mapped through block_stash's restore or dropped. Player
profiles do not travel - they belong to the campaign, and a restored activity is a new set of
scenes. Deleting an activity or a course removes its configuration, cards and stash mappings and
the progress entries of its scenes; profiles, labels and designs stay. A course reset that deletes
quiz attempts also clears the scene progress of the course's quizzes.

The game page from the first paint
----------------------------------

On an attempt page of a running game the server marks the body `smg-game-pending`, and
`styles.css` hides the native question area behind the mode's frame until the engine has built
the stage (`smg-game-ready`) or given up (`smg-game-failed`, standard view). A small script printed with
the page holds the frame from the first paint on (`smg-game-booting`): it gives way at once when the
engine cannot be loaded, and after 30 seconds when it does not arrive; the standard view then stays, a
late engine does not replace it. So a slow start never flashes the native question. Without JavaScript
none of this applies; if not even that script runs, the native page is revealed after 8 seconds.
Profile, narrative and the way on are extras: the stage waits a moment for them, stands without them, and
takes them when they arrive.

Subplugins
----------

Game modes are subplugins of type `stackmathgamemode`, installed under `mode/`:

* **stackmathgamemode_rpg** — fantasy RPG. Mana, freed fairies, teleport-style scene transitions.
* **stackmathgamemode_exitgames** — escape game. Locks, clues and a countdown towards an exit.
* **stackmathgamemode_wisewizzard** — mentor-guided tutorial. A wizard comments on each answer.

A mode owns its rendering and nothing else. It receives the resolved game state from the core
engine and returns an `onAnswer` handler; it does not talk to the server, and it does not decide
where the player goes next. That separation is what keeps a fourth mode a small piece of work.

### Machine friends (RPG encounters)

An RPG design can declare encounters in its `mechanics.json` (`"version": 2`): machines with an id,
a role (`enemy`, `boss`) and sprite sequences `idle`, `action`, `reaction`, `tamed`, `companion`
(each: asset key, frames 1-64, fps 1-60, frame size, `anchorY`, `facing`, `loop`); the order in which
scenes meet them (or pinned slots); `companions.limit` (3, 5 or 7); hero sequences (`idle`, `run`,
`windup`, `throw`, `recovery`, `celebrate`); an optional `projectile`, the thrown tool drawn apart from the hero; gear `stages` by
number of tamed machines, each with an overlay (`asset`) or movements of its own (`sequences`; a state left
out falls back to the hero's); and `worlds`, one per level: a horizontally seamless tile, an optional
section `enter` that leads into it from the world before, and the shares of the height at which `horizon`
and `ground` lie, which have to agree. Each scene of a level stands half a stage further along its world.
The Studio validates all of it on import (`encounter_schema`); a design without encounters keeps the
classic RPG. `php cli/check_design.php --dir=PATH` looks into the files themselves: strip sizes, alpha
channel, frames that touch their edge, feet off the ground line, seams between sections. Everything that
moves is only a picture of what the server has already recorded; with reduced motion the end state is
shown at once, and whether a machine is tamed is also said in words and with a mark. A machine is tamed only by
the server-confirmed first solve of its scene - nothing on the client pays or tames - and the last n
tamed encounters follow the hero. `tests/fixtures/designs/rpg_industry` is a synthetic placeholder
design with the full structure; it is not the commissioned artwork.


Scheduled Tasks
---------------

* **Remove old game log entries** (`task\purge_eventlog`, daily): deletes game log rows older than
  `eventlogretentiondays`.
* Ad-hoc **`task\retry_stash_grant`**: a stash reward that could not be granted when the scene was
  solved is owed and retried up to five times, five minutes apart; it is never paid twice.


How this plugin works / Pitfalls
--------------------------------

The runtime is a chain, and every link matters:

1. On a quiz attempt page a `before_http_headers` hook checks whether a game is enabled for the
   activity and, if so, injects the AMD bootstrap. Note the detection is via `SCRIPT_FILENAME`,
   not `$PAGE->pagetype` — the latter is not yet populated when that hook fires.
2. `game_engine.js` fetches the configuration, the profile, the narrative and the next node,
   then loads the mode subplugin's AMD module and hands it the resolved state.
3. Answering calls a web service instead of submitting the page. The question is re-rendered
   from a fragment endpoint, so feedback appears without a full reload. The endpoint serves running
   attempts only; a finished attempt is reviewed on Moodle's review page.
4. Branch resolution decides the next slot from the outcome and the slot's configuration. The
   server decides the outcome once and returns it with the answer, so the client's follow-up
   requests resolve the same rule. A mark always decides first: a solved scene is `gradedright`,
   any other mark - wrong, partial, invalid - is `gradedwrong`. Only an answer that is stored but
   carries no mark at all, such as a reflection a teacher grades by hand, is `complete`. A wrong
   answer stays on the scene unless the author configured a rule for it (a help scene, an early
   end); `complete` without a rule of its own moves on like the default. On a page with several questions the server decides which one is presented - the active
   quest stage, the offered alternative - and the navigation carries that slot in the URL
   (`smgslot`), honoured only when the player may play it.

**Pitfalls worth knowing before debugging:**

* `cmid`, not `quizid`, is the source of truth throughout the data model. It encodes the full
  context and leaves the door open for module types other than quiz.
* A quiz whose `preferredbehaviour` is not `stackmathgame` will not start a game, however
  complete its game settings look.
* Asset URLs come from the design's runtime asset map, resolved server-side from the package
  manifest. Modes must use asset **keys**; a mode that builds its own path will break the moment
  a design is imported rather than bundled.


Theme support
-------------

This plugin is developed and tested on Moodle Core's Boost theme. It should also work with Boost
child themes, including Moodle Core's Classic theme. However, we can't support any other theme
than Boost.

The game runtime injects its own markup into the quiz attempt page and styles it itself, so a
theme that heavily rewrites `mod_quiz` output may need adjustment.


Plugin repositories
-------------------

This plugin is not published in the Moodle plugins repository.

The latest development version can be found on Github:
https://github.com/ralferlebach/moodle-local_stackmathgame


Bug and problem reports / Support requests
------------------------------------------

This plugin is carefully developed and thoroughly tested, but bugs and problems can always
appear.

Please report bugs and problems on Github - security problems as described in `SECURITY.md`:
https://github.com/ralferlebach/moodle-local_stackmathgame/issues

We will do our best to solve your problems, but please note that due to limited resources we
can't always provide per-case support.


Feature proposals
-----------------

Due to limited resources, the functionality of this plugin is primarily implemented for our own
local needs and published as-is to the community. We are aware that members of the community
will have other needs and would love to see them solved by this plugin.

Please issue feature proposals on Github:
https://github.com/ralferlebach/moodle-local_stackmathgame/issues

Please create pull requests on Github:
https://github.com/ralferlebach/moodle-local_stackmathgame/pulls

We are always interested to read about your feature proposals or even get a pull request from
you, but please accept that we can handle your issues only as feature _proposals_ and not as
feature _requests_.


Moodle release support
----------------------

| Moodle | PHP tested | Databases tested |
|---|---|---|
| 4.5 (LTS) | 8.2, 8.3 | PostgreSQL 16, MariaDB 10.11 |
| 5.0 | 8.2, 8.3, 8.4 | PostgreSQL 16, MariaDB 10.11 |
| 5.2 | 8.3, 8.4 | PostgreSQL 16, MariaDB 10.11 |
| 5.3 | 8.3, 8.4 | PostgreSQL 17, MariaDB 11.4 |

These versions are supported: every change is tested on them, and problems on them are bugs. Moodle 5.3 itself
requires PHP 8.3, PostgreSQL 17 or MariaDB 11.4, the `sodium` extension and `max_input_vars` of at least 5000;
when moving a site from 5.2 to 5.3, bring the database server to that version first. Moodle 5.1 lies in
between: `version.php` can only name a range, so it installs without a warning, but it is not in the test
matrix and nothing is promised for it. Fixes go into the latest version of the plugin only.

In practice the supported range is also bounded by `qtype_stack`: this plugin cannot support a
Moodle version that STACK itself does not.

If you encounter problems with a newer major release of Moodle — or can confirm that this plugin works
with it — please let us know on Github.


Translating this plugin
-----------------------

This Moodle plugin is provided with English and German language packs only. Translations into
other languages must be managed through AMOS (https://lang.moodle.org), where they will become
part of Moodle's official language pack.

As the plugin creator, we continue to maintain the German translation. For all other languages,
we kindly ask you to contribute your translations directly in AMOS.

Note that narrative text inside a design package is content, not interface text, and is
translated by editing the design in the Game Design Studio rather than through AMOS.


Right-to-left support
---------------------

This plugin has not been tested with Moodle's support for right-to-left (RTL) languages.
If you want to use this plugin with a RTL language and it doesn't work as-is, you are free to
send us a pull request on Github with modifications.


Development
-----------

The [repository](https://github.com/ralferlebach/moodle-local_stackmathgame) has everything needed for
development, which the release package leaves out: the
[development environment](https://github.com/ralferlebach/moodle-local_stackmathgame/blob/develop/docs/ENTWICKLUNGSUMGEBUNG.md)
(German), [coverage and static analysis](https://github.com/ralferlebach/moodle-local_stackmathgame/blob/develop/docs/QUALITY.md)
and [how to contribute](https://github.com/ralferlebach/moodle-local_stackmathgame/blob/develop/CONTRIBUTING.md).
In the package: `docs/CHANGELOG.md`, `docs/OPERATION.md`, `docs/DEPENDENCIES.md`, `docs/ENTRYPOINTS.md`,
`docs/ASSET_PROVENANCE.md`. Security problems: `SECURITY.md`. In short:

```bash
make check          # PHPCS, PHPDoc, ESLint, Mustache, PHPMD, PHPCPD, PHPUnit
make fix            # auto-fix style and PHPDoc, rebuild AMD
make playwright     # browser journeys against a live site
make load-seed      # seed a course + token for the load tests
```

`make check` is a fast local pre-check; GitHub CI is the authoritative test run.


Maintainers
-----------

The plugin is maintained by\
Ralf Erlebach


Copyright
---------

The copyright of this plugin is held by\
Ralf Erlebach

The RPG mode is derived from `alquiz-fantasy-bg-ver3.js`, © 2022 Malte Neugebauer,
Hochschule Bochum, used under the MIT Licence.

The artwork of that prototype was **not** carried over. It used sprites from craftpix.net and UI
elements from freepik, neither of which may be redistributed inside a published Moodle plugin.
Every graphic shipped here is a placeholder created for this plugin and licensed GPL v3 with the
rest of it — see `mode/*/packages/*/LICENSE.txt`.

Individual copyrights of individual developers are tracked in PHPDoc comments and Git commits.

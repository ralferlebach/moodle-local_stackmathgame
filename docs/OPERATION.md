# Installing, upgrading, backing up, going back

## Installing

1. Install `qtype_stack` (with a working Maxima - its health check has to pass), `qbehaviour_stackmathgame`
   and `filter_shortcodes` in at least the versions of `docs/DEPENDENCIES.md`.
2. Unpack the release ZIP so that `local/stackmathgame/version.php` exists (from Moodle 5.1 on:
   `public/local/stackmathgame/version.php`), or upload it under *Site administration → Plugins →
   Install plugins*. Its name does not matter, the folder inside has to be `stackmathgame`.
3. Run the upgrade (*Notifications* or `php admin/cli/upgrade.php`).
4. Cron has to run: owed stash rewards, the repair of old progress and the clean-up of the log are tasks.

Take the ZIP offered as a release, with its SHA-256 next to it. The "Download ZIP" of a branch holds the
developer version with tests and tools.

## Upgrading

0. Moving to Moodle 5.3 at the same time: that version needs PostgreSQL 17 or MariaDB 11.4 and PHP 8.3. Update
   the database server first, then Moodle, then check the plugin; the plugin runs on 5.2 and 5.3 alike.
1. **Back up the database and `moodledata` first.** Moodle cannot downgrade a plugin; this backup is the
   way back.
2. Replace the folder `local/stackmathgame` as a whole: delete the old one, then unpack. Unpacking over it
   leaves files behind that later versions removed.
3. Run the upgrade, then purge the caches if the site does not do it by itself.
4. Afterwards, on sites that used the game before 2026122400: the ad-hoc task
   `\local_stackmathgame\task\attribute_scenes` runs once with cron. It checks which question an old scene
   entry was earned for. It is kept when the records leave only one possibility: the attempt that was open
   at that moment holds that question with a right answer, and the log has every submission the entry counts
   (so entries older than the log's retention cannot be shown). Everything else is **set aside, not
   deleted** (`unattributed` in the profile, with the reason), and is played again by the student. Points,
   items and the order of companions stay as they are. The task's output gives the numbers. It can be run
   again without changing anything further, and by hand:
   `php admin/cli/adhoc_task.php --execute --classname='\local_stackmathgame\task\attribute_scenes'`.

5. Rewards that were still owed from before 2026122300 did not record how many items were earned. Such a
   debt is paid when the reward's settings have not been touched since the solve. Otherwise it stays open
   instead of paying today's number: `php local/stackmathgame/cli/open_rewards.php` lists these rewards and
   settles them one by one (`--pay=N` or `--close`), through the same once-only ledger as every other.

The upgrade is tested from 2026090252 on. Running attempts survive; students should not be in the middle of one during the upgrade, as with any upgrade.

## Backup and restore of courses

A course backup contains the game settings, direction cards and stash mappings of its quizzes, not the
players' progress: that belongs to the campaign (label), not to the course. After restoring on another
site: a missing design leaves the game switched off with the default design - import the design (*Game
Design Studio → export/import*) and switch the game on again. Progress is part of the **database** backup
only, and of a person's privacy export.

## Going back

There is no downgrade. To return to an earlier version: maintenance mode on, restore the database **and**
`moodledata` from the backup taken before the upgrade, put the old plugin folder back, purge the caches,
maintenance mode off. Everything students did after the upgrade is lost with that, including their quiz
attempts of that time - so check on a copy of the site first.

To stop the game without going back: switch it off per quiz in the game settings, or set the quiz to
another question behaviour. The quizzes then run as ordinary quizzes, the attempts and marks are not
affected, and the progress stays for later. Uninstalling the plugin deletes all its tables.

## What to look at when something is wrong

* *Game settings* of a quiz lists what is missing for the game to start.
* *Site administration → Server → Tasks → Ad hoc tasks*: failing `retry_stash_grant` or `attribute_scenes`.
* `cli/open_rewards.php` lists rewards that wait for a decision (see "Upgrading").
* The log table is kept for `eventlogretentiondays` days (default 365).
* A page that shows the plain quiz with "the game could not be started" gave way on purpose: the answers
  count as always.

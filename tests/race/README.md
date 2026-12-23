# Races between real processes (issues #9, #22, #24)

`race_runner.php` runs each scenario in a process of its own and checks the outcome in the database.
A scenario starts process A (`race_child.php`) with a pause point, waits until A has *reached* it,
then starts process B and watches it for a few seconds: B either finishes (it did not depend on
anything A holds) or is still waiting for a lock A holds. Then A is let go. The order is a fact the
runner observes, not a sleep.

The pause points are `\local_stackmathgame\local\testing\race_barrier::reach()` calls in the
production code (`submit_before_write`, `grant_before_profile_lock`, `grant_before_item_write`, `pending_before_profile_lock`, `fallback_before_queue`, ...).
They do nothing unless the process is a CLI script that defined `LOCAL_STACKMATHGAME_RACE_DIR`
and `LOCAL_STACKMATHGAME_RACE_PAUSE` - only `race_child.php` does that.

Run on a development site with STACK, a CAS, block_stash and the composer development dependencies
(the data generators need them) - never on a production site:

    cd <moodle>
    php local/stackmathgame/tests/race/race_runner.php                 # every scenario
    php local/stackmathgame/tests/race/race_runner.php --scenario=grant_vs_reset
    php local/stackmathgame/tests/race/race_runner.php --keep          # keep the fixture courses

| Scenario | A (paused) | B | Checked |
|---|---|---|---|
| `submit_submit_after_reorder` | answer, swapped scene 1 | answer, swapped scene 2 | B waits for the profile lock; both solved, fractions, `solvedat`, XP exact |
| `submit_vs_ledger_after_reorder` | answer on a moved scene | retry task writes the other scene's ledger | ledger survives, item paid once, a second retry pays nothing |
| `submit_vs_reset` | answer | progress reset | the later reset wins, nothing resurrected |
| `grant_vs_reset` | retry, decided, before the profile lock | progress reset | no item, no ghost ledger, refusal logged |
| `grant_vs_replace` | retry, decided | question replaced | no item, refused as `questiongone` |
| `grant_vs_privacy_delete` | retry, decided | privacy deletion of the user | profile gone, no item, no retry task left |
| `two_scenes_same_item` | grant of scene 1, holding the item lock | answer and grant of scene 2 | B waits for the item lock; two items, two ledgers, XP exact |
| `node_two_variants` | answer, variant 1 of a pick-2 node | answer, variant 2 | B waits for the node lock; two positions paid, each once |
| `pending_vs_reset_and_new_solve` | answer whose grant failed, before its note | reset, then the same scene answered again | the new answer is refused while A holds the scene; no note, no task; answered again: a first solve, paid once |
| `fallback_vs_reset_and_new_solve` | answer whose grant and note failed, before the fallback queues | reset; afterwards a new solve whose grant fails | the fallback task carries the old solve's identity: pays nothing, leaves the new note; the new debt is paid once |
| `pending_vs_reward_change` | answer whose grant failed, before its note | the teacher changes the scene's reward | note and task name the item planned at the solve; neither item paid, `itemchanged` for good |
| `pending_vs_reset_and_new_solve_local` | as `pending_vs_reset_and_new_solve`, local inventory | | the same, on the local inventory path |
| `quantity_change_vs_immediate_grant` | answer, before the grant takes the profile lock | the teacher changes the quantity of the same reward | the quantity planned at the solve is paid, once |
| `quantity_change_vs_pending` | answer whose grant failed, before its note | the same change of quantity | the retry pays the planned quantity, once |
| `quantity_change_vs_fallback` | answer whose grant and note failed, before the fallback queues | the same change of quantity | the fallback pays the planned quantity, once |

The full list, including the migration and numbering scenarios, is `$scenarios` in `race_runner.php`.

Counterproof: the same scenarios against `2d87a383` with only the pause points added reproduce the
static findings of the re-audit (lost solve, lost ledger and a second payment, resurrected progress,
paid ghost grants).

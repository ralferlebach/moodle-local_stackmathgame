# Entry points and what guards them

Every way a request reaches the plugin, who may use it and the test that shows the refusal. A new entry
point belongs in this table. The web services are taken from `db/services.php` by the test itself.

| Entry | Who | Guard | Refusals tested in |
|---|---|---|---|
| `studio.php` (view) | `viewstudio` (system) | `require_login`, `require_capability` | `capability_test`, Behat |
| `studio.php?action=edit` | `managethemes` | capability, Moodle form (session key) | `studio_storage_test`, `design_edit_form_test` |
| `studio.php?action=import` | `manageassets` | capability, form; package checked before anything is stored | `design_validator_test`, `package_read_limits_test`, `encounter_schema_test` |
| `studio.php?action=export` | `managethemes` | session key, capability | `design_exporter_test` |
| `quiz_settings.php` | `configurequiz` (activity) | `require_login($course, false, $cm)`, capability; `cmid` and `quizid` have to match; `managelabels` for a new label, checked again when saving | `quiz_settings_service_test`, `label_rights_test`, Behat |
| `flow.php` | `configurequiz` (activity) | as above; `sync` and `bulk` by POST with session key only | `tests/security/get_guard.php`, Behat |
| `settings.php` | site administrators | `$hassiteconfig` | Moodle |
| Artwork (`pluginfile.php/…/designasset`) | logged-in accounts, no guests | system context and design area only; a design that is switched off: `viewstudio` | `entry_points_test` |
| 13 web services / AJAX (`db/services.php`) | `play`, `search_labels`: `configurequiz` (activity) | `validate_context` (login, enrolment, visibility), capability; the writing ones and the question fragment also the session key, own running attempt, slot on offer | `entry_points_test` (each one: guest, not enrolled, hidden activity), `runtime_endpoints_security_test`, `read_endpoints_test`, `progress_endpoint_security_test` |
| Shortcodes `[smg…]` | the viewer of the page | output escaped; the leaderboard: course page, enrolment, `viewleaderboard`, groups | `leaderboard_scope_test`, `shortcodes_test` |
| Attempt page hook | the attempt's player | reads only; the attempt page's own checks apply | `output_hooks_test` |
| Backup / restore | Moodle's backup rights | no player data; items and designs matched, never taken by number | `lifecycle_test` |
| Tasks, observer, delete and reset callbacks | cron, core | no request data | `grant_ledger_test`, `scene_attribution_test`, `lifecycle_test` |
| `cli/rebuild_questionmap.php`, `cli/check_design.php` | shell access | `CLI_SCRIPT`; the second reads only, and only below the given folder | `question_map_service_test`, `encounter_assets_test` |

Files under `tests/`, `db/`, `classes/` and `backup/` do nothing when called through the web server: they
end at `MOODLE_INTERNAL` or define classes only. The load, browser and race tools are not in the release.

**What the server trusts.** Nothing the browser says about points, solved scenes or the way on: an answer
is marked by the question engine, and `submit_answer` derives everything else from that (issue #21).

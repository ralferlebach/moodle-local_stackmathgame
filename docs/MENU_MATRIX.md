# Where the game's pages are reached (issue #13)

How a teacher reaches the game's pages through Moodle's normal navigation, by role, Moodle
version and screen width. "Verified" names the run that clicked through it; anything not
verified is marked as such.

## Entries

| Page | Reached from | Shown to |
|---|---|---|
| Game settings | Quiz → secondary navigation → **More** → **Game settings** | `local/stackmathgame:configurequiz` (editing teacher, manager) |
| Game settings | Quiz → **Questions** / **Edit quiz** → tertiary select → **Game settings** | same |
| Game flow | Game settings → **Game flow** button | same |
| Game Design Studio | Site administration → Plugins → Local plugins → STACK Math Game → **Game Design Studio** | `local/stackmathgame:managethemes` / `viewstudio` |
| Game settings, Game flow | – | **not** shown to students (no capability) |

## Matrix

| Moodle / theme | Width | Role | More → Game settings | Tertiary select | Flow from settings | Verified by |
|---|---|---|---|---|---|---|
| 4.5 / Boost | 1280 px | manager | yes | yes | yes | Playwright `game-settings-ui.spec.js`, `game-full-ui.spec.js`; Behat `quiz_game_settings.feature`, `flow_editor.feature` |
| 4.5 / Boost | 1280 px | editing teacher | yes | yes | yes | Playwright `game-settings-ui.spec.js`; Behat `quiz_game_settings.feature` |
| 4.5 / Boost | 1280 px | student | absent | absent | – | Playwright `game-settings-ui.spec.js` |
| 4.5 / Boost | 390 px | manager | yes (inside "More") | – | – | Playwright `game-settings-ui.spec.js` (390 px case) |
| 4.5 / Boost | 1366 / 390 px | manager, editing teacher, student | yes / yes / absent (mouse and keyboard) | – | – | Playwright `menu-check.spec.js` (one-off, `PW-45-menu-multifield`, 15.12.2026) |
| 5.0 / Boost | 1366 / 390 px | manager, editing teacher, student | yes / yes / absent (mouse and keyboard) | – | – | Playwright `menu-check.spec.js` (one-off, `PW-50-menu-check`) and `game-settings-ui.spec.js` (7 cases, `PW-50-menu-settings`), 15.12.2026, MariaDB |
| 5.2 / Boost | any | any | not verified in a browser (no 5.2 site in the local environment) | not verified | not verified | PHPUnit only (CI matrix) |
| Classic theme | any | any | not verified | not verified | not verified | – |

## How to check by hand

1. Sign in as an editing teacher of the course, open the quiz.
2. In the secondary navigation open **More**; **Game settings** must be listed.
3. Open **Questions**; the tertiary select at the top must offer **Game settings**.
4. In **Game settings**, the **Game flow** button opens the flow of this quiz.
5. Narrow the window to about 390 px: the secondary navigation collapses into **More**, which
   must still list **Game settings**.
6. Repeat as a student: none of these entries may appear.

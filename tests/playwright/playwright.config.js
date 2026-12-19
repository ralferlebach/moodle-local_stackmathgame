// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Playwright configuration for the local_stackmathgame browser tests.
 *
 * @module     local_stackmathgame/playwright.config
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { defineConfig } = require('@playwright/test');

module.exports = defineConfig({
  testDir: '.',
  // The UI journeys in e2e/ have their own configuration (playwright.e2e.config.js), their own
  // seed (.github/e2e-seed.php) and their own workflow. Discovered here they ran without that
  // seed and failed for a missing participant (issue #18).
  testIgnore: ['e2e/**', 'node_modules/**'],
  timeout: 60000,
  expect: { timeout: 10000 },
  // No retry (issue #18): a test that passes only on its second run is not passing, and a retry
  // hid the attempt-start race between two workers playing as the same student.
  retries: 0,
  // One worker per seeded student (seed.php, SMG_STUDENT_WORKERS): helpers.studentAccount() gives
  // each worker its own, so no two workers ever start the same attempt.
  workers: Math.max(1, parseInt(process.env.SMG_STUDENT_WORKERS || '1', 10)),
  use: {
    baseURL: process.env.SMG_BASE_URL || 'http://localhost:8000',
    headless: true,
    // Captured on every run, not just on failure: a green run's trace documents the intended
    // journey end to end and its screenshots are usable as illustrations.
    screenshot: 'on',
    trace: 'on',
    // A recording of the failing run makes a diagnosis possible without reproducing it locally.
    video: 'on',
  },
  reporter: [['list'], ['html', { open: 'never' }]],
});

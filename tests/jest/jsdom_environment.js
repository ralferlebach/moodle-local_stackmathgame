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
 * Jest test environment on a jsdom with a fixed parse5.
 *
 * jest-environment-jsdom pins jsdom 26, whose parse5 7.x is affected by GHSA-wp8c-jm64-5g84
 * (fixed only in parse5 8.1.1, and parse5 7 has no fixed release). Jest 30 builds its jsdom
 * environment from @jest/environment-jsdom-abstract and lets the project supply the jsdom it
 * runs on, which is the documented way to use a newer jsdom - so the tests keep running on the
 * same environment class, only on a jsdom whose parse5 is fixed.
 *
 * @module     local_stackmathgame/tests/jsdom_environment
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const JSDOMEnvironment = require('@jest/environment-jsdom-abstract').default;
const jsdom = require('jsdom');

/** Jest environment class: the abstract jsdom environment bound to the project's jsdom. */
class Environment extends JSDOMEnvironment {
    /**
     * @param {Object} config Jest project config.
     * @param {Object} context Jest environment context.
     */
    constructor(config, context) {
        super(config, context, jsdom);
    }
}

module.exports = Environment;

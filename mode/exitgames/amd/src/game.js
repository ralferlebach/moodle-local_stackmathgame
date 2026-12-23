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
 * ExitGame mode game module for local_stackmathgame.
 *
 * Implements adaptive quiz navigation with speech-bubble feedback.
 * On gradedright: jumps forward or to the boss slot.
 * On gradedwrong: branches to support questions.
 *
 * Based on alquiz.js (c) 2022 Malte Neugebauer, Hochschule Bochum (MIT Licence).
 * Adapted for the local_stackmathgame subplugin AMD module contract.
 *
 * Contract: export an init(gameState) function that returns an object with
 * an onAnswer(response, store) method.
 *
 * @module     stackmathgamemode_exitgames/game
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['local_stackmathgame/game_core'], function(GameCore) {

    'use strict';

    /**
     * Return the element that shows the stage counter, creating it on first use.
     *
     * Created lazily: a quiz whose pages hold one question each never has a group, and an empty
     * element in every HUD would be markup nobody asked for.
     *
     * @param {Element} parent The container to attach it to.
     * @returns {Element|null} The element, or null when there is no container.
     */
    function stageElement(parent) {
        if (!parent) {
            return null;
        }
        var existing = parent.querySelector('.smg-exit-stage');
        if (existing) {
            return existing;
        }
        var element = document.createElement('div');
        element.className = 'smg-exit-stage small text-muted d-none';
        // Announced politely: the counter changes as a side effect of answering, and an assertive
        // region would interrupt what the screen reader is saying about the answer itself.
        element.setAttribute('aria-live', 'polite');
        parent.appendChild(element);
        return element;
    }

    /**
     * Build a slot-keyed navigation map from the questionmap array.
     *
     * @param {Array} questionmap Array of questionmap objects from get_quiz_config.
     * @returns {Object} Map of slotnumber (string) to configjson object.
     */
    function buildSlotMap(questionmap) {
        var map = {};
        (questionmap || []).forEach(function(row) {
            var cfg = null;
            try {
                cfg = row.configjson ? JSON.parse(row.configjson) : null;
            } catch (e) {
                cfg = null;
            }
            map[String(row.slotnumber)] = cfg || GameCore.defaultConfig();
        });
        return map;
    }

    /**
     * Inject shared bubble and nav styles for ExitGame mode.
     *
     * @returns {void}
     */
    function injectStyles() {
        if (document.getElementById('smg-exitgame-styles')) {
            return;
        }
        var style = document.createElement('style');
        style.id = 'smg-exitgame-styles';
        style.textContent = [
            /* Speech bubble */
            '.smg-eg-bubble {',
            '  position: relative;',
            '  background: #fcefdc;',
            '}',
            // The height is reserved before the image has loaded: without it the question and
            // everything below jumped down by up to 96px once the sprite arrived (issue #20).
            '.smg-eg-guide {',
            '  height: 96px;',
            '  width: auto;',
            '  max-width: 100%;',
            '  max-height: 96px;',
            '  margin-bottom: .25rem;',
            '}',
            '.smg-eg-bubble-spacer {',
            '  background: #fcefdc;',
            '  padding: 1.125em 1.5em;',
            '  font-size: 1.1em;',
            '  border-radius: 1rem;',
            '  box-shadow: 0 .125rem .5rem rgba(0,0,0,.3), 0 .0625rem .125rem rgba(0,0,0,.2);',
            '  margin-bottom: 1em;',
            '}',
            '.smg-eg-bubble::before {',
            '  content: "";',
            '  position: absolute;',
            '  width: 0;',
            '  height: 0;',
            '  top: 100%;',
            '  left: 1.5em;',
            '  border: .75rem solid transparent;',
            '  border-bottom: none;',
            '  border-top-color: #fcefdc;',
            '  filter: drop-shadow(0 .0625rem .0625rem rgba(0,0,0,.1));',
            '}',
            /* Navigation button */
            '.smg-eg-next {',
            '  margin-top: .5em;',
            '  display: inline-block;',
            '}',
        ].join('\n');
        document.head.appendChild(style);
    }

    /**
     * Build the speech bubble DOM element and insert it before the first question.
     *
     * @returns {Element} The bubble element.
     */
    function buildBubble() {
        var bubble = document.createElement('div');
        bubble.className = 'smg-eg-bubble';
        bubble.style.display = 'none';
        var first = GameCore.currentQuestion();
        if (first && first.parentNode) {
            first.parentNode.insertBefore(bubble, first);
        }
        return bubble;
    }

    /**
     * Show narrative text from the slot config in the bubble element.
     *
     * @param {Element}  bubble   The bubble DOM element.
     * @param {Object}   slotMap  Map of slot → configjson.
     * @param {number}   slot     Current slot number.
     * @param {string}   sceneKey Narrative key: 'intro', 'success', or 'fail'.
     * @returns {void}
     */
    function showBubble(bubble, slotMap, slot, sceneKey) {
        var cfg = slotMap[String(slot)];
        var text = cfg && cfg.narrative && cfg.narrative[sceneKey]
            ? cfg.narrative[sceneKey]
            : '';
        if (!text || !bubble) {
            return;
        }
        bubble.innerHTML = GameCore.escapeHtml(text);
        bubble.style.display = 'block';
    }

    /**
     * Show the guide sprite matching the current mood.
     *
     * The ExitGames manifest declares guide_happy and guide_think; neither was ever requested
     * before, so the design's own artwork never reached the screen and a wrong asset URL was
     * indistinguishable from a correct one.
     *
     * @param {Object} gameState The state handed to init().
     * @param {Element} bubble The speech bubble to attach the guide to.
     * @param {boolean} solved Whether the last answer was correct.
     * @returns {void}
     */
    function showGuide(gameState, bubble, solved) {
        var url = GameCore.assetUrl(gameState, solved ? 'guide_happy' : 'guide_think');
        var guide = document.querySelector('.smg-eg-guide');
        if (!url) {
            if (guide) {
                guide.style.display = 'none';
            }
            return;
        }
        if (!guide) {
            guide = document.createElement('img');
            guide.className = 'smg-eg-guide';
            // Decorative: the guide echoes the feedback text, it does not add information.
            guide.alt = '';
            guide.setAttribute('role', 'presentation');
            if (bubble && bubble.parentNode) {
                bubble.parentNode.insertBefore(guide, bubble);
            }
        }
        guide.src = url;
        guide.style.display = 'block';
    }

    /**
     * Update the next-question navigation control from the server's resolved navigation.
     *
     * @param {Object} response The submit response, carrying the resolved navigation.
     * @returns {void}
     */
    function updateNav(response) {
        var nextBtn = document.querySelector('.smg-eg-next');
        if (!nextBtn) {
            nextBtn = document.createElement('a');
            nextBtn.className = 'btn btn-primary smg-eg-next';
            var shell = document.querySelector('.smg-runtime-shell');
            if (shell) {
                shell.appendChild(nextBtn);
            }
        }
        var decision = GameCore.navigationFrom(response);
        GameCore.applyNavigation(nextBtn, decision);
        // Where the player stands inside a quest or a set of alternatives. Rendered by the
        // shared helper so all three modes agree on when a group is worth mentioning.
        GameCore.applyGroupProgress(
            // The button's own container, so the counter sits with the navigation and the
            // lookup does not depend on a variable declared inside a branch above.
            stageElement(nextBtn.parentNode),
            decision,
            M.util.get_string('stageprogress', 'local_stackmathgame')
        );
    }

    // ── Public interface ───────────────────────────────────────────────────

    /**
     * Initialise the ExitGame mode.
     *
     * Called by game_engine after bootstrapping quiz data.
     *
     * @param {Object} gameState Bootstrap data from game_engine.
     * @param {Object} gameState.config PHP config passed via js_call_amd.
     * @param {Object} gameState.design Design record from server.
     * @param {Object} gameState.profile Player profile.
     * @param {Array}  gameState.questionmap Array of questionmap rows.
     * @param {Array}  gameState.narrative Initial narrative lines.
     * @returns {{onAnswer: Function}} Game module interface.
     */
    function init(gameState) {
        injectStyles();
        var slotMap = buildSlotMap(gameState.questionmap);
        var bubble = buildBubble();
        showGuide(gameState, bubble, true);
        // From the engine, which reads it from Moodle's own question id. Looking for a
        // data-smg-slot attribute here found nothing, because nothing sets it.
        var currentSlot = parseInt(gameState.currentslot || 0, 10) || 0;

        // Show intro narrative on page load.
        if (currentSlot) {
            showBubble(bubble, slotMap, currentSlot, 'intro');
        }

        // The way on at once where nothing is left to answer: an instruction scene, and a scene
        // solved on an earlier visit or before a reload. As in the other two modes.
        var cfg = slotMap[String(currentSlot)] || {};
        var type = cfg.scene && cfg.scene.type ? cfg.scene.type : '';
        var showRecord = function() {
            var solvedBefore = currentSlot > 0 && GameCore.isSlotSolved(gameState, currentSlot);
            if ((type === 'instruction' || solvedBefore) && gameState.navigation) {
                updateNav({navigation: gameState.navigation});
            }
        };
        showRecord();
        // The stage counter of a quest or a set of alternatives, as the page opens (issue #9).
        var groupAtLoad = GameCore.groupAtLoad(gameState.config);
        if (groupAtLoad) {
            GameCore.applyGroupProgress(
                stageElement(document.querySelector('.smg-runtime-shell')),
                groupAtLoad,
                M.util.get_string('stageprogress', 'local_stackmathgame')
            );
        }

        return {
            /**
             * The profile or the way on arrived after the stage was built (issue #20, AK04).
             *
             * @returns {void}
             */
            onLate: showRecord,

            /**
             * React to a submit_answer response.
             *
             * Updates the speech bubble and navigation button.
             *
             * @param {Object} response The submit_answer web service response.
             * @returns {void}
             */
            onAnswer: function(response) {
                var slot = response.slot || currentSlot;
                var solved = !!response.cannext;
                showBubble(bubble, slotMap, slot, solved ? 'success' : 'fail');
                updateNav(response);
                showGuide(gameState, bubble, !!response.cannext);
            }
        };
    }

    return {init: init};
});

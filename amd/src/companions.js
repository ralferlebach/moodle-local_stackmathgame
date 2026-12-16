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
 * Encounters, companions, worlds and hero stages of a design (issue #30), as plain decisions.
 *
 * Everything here is derived from two inputs: the design's declarative mechanics (validated on
 * the server by encounter_schema) and the player's authoritative scene progress as the server
 * exports it. Nothing is decided by animations or browser state: a machine counts as a companion
 * only when the server's record says its scene is solved, so a wrong or partial answer, a reload
 * or going back can never add, double or lose one.
 *
 * Kept free of DOM work so the rules can be tested on their own; the RPG mode draws them.
 *
 * @module     local_stackmathgame/companions
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    /** @type {number[]} The companion limits a design may choose. */
    var LIMITS = [3, 5, 7];

    /** @type {number} The limit when the design names none. */
    var DEFAULT_LIMIT = 5;

    /**
     * The design's encounter mechanics, or null when it has none (the legacy RPG then applies).
     *
     * @param {Object} mechanics The design's decoded mechanics.
     * @returns {Object|null} The mechanics when they declare machines.
     */
    function encountersOf(mechanics) {
        var enc = mechanics && mechanics.encounters;
        if (!enc || !Array.isArray(enc.machines) || enc.machines.length === 0) {
            return null;
        }
        return enc;
    }

    /**
     * The machine a scene's encounter shows.
     *
     * A design may pin machines to slots ("slots": {"3": "press"}); otherwise the declared order
     * repeats, so a quiz longer than the list meets the same types again - as encounters of their
     * own, each with its own scene.
     *
     * @param {number} slot The scene's slot.
     * @param {Object} mechanics The design's mechanics.
     * @returns {Object|null} The machine definition.
     */
    function machineForSlot(slot, mechanics) {
        var enc = encountersOf(mechanics);
        if (!enc || !(slot > 0)) {
            return null;
        }
        var byid = {};
        enc.machines.forEach(function(machine) {
            byid[machine.id] = machine;
        });
        var pinned = enc.slots && enc.slots[String(slot)];
        if (pinned && byid[pinned]) {
            return byid[pinned];
        }
        var order = Array.isArray(enc.order) && enc.order.length ? enc.order : enc.machines.map(function(m) {
            return m.id;
        });
        return byid[order[(slot - 1) % order.length]] || null;
    }

    /**
     * The companion limit of a design: 3, 5 or 7.
     *
     * @param {Object} mechanics The design's mechanics.
     * @returns {number} The limit.
     */
    function limitOf(mechanics) {
        var limit = Number(mechanics && mechanics.companions && mechanics.companions.limit);
        return LIMITS.indexOf(limit) === -1 ? DEFAULT_LIMIT : limit;
    }

    /**
     * Every encounter the player has tamed, in the order they were tamed.
     *
     * An encounter is a scene, not a machine type: taming the excavator of scene 1 and the
     * excavator of scene 6 gives two companions. The order is the server's first-solve time,
     * then the slot, so it is the same on every load.
     *
     * @param {Object} slots The scene entries of the activity, by slot, as the server exports them.
     * @param {Object} mechanics The design's mechanics.
     * @returns {Array<{slot: number, machine: Object, since: number}>} The tamed encounters.
     */
    function tamedEncounters(slots, mechanics) {
        if (!encountersOf(mechanics) || !slots || typeof slots !== 'object') {
            return [];
        }
        var tamed = [];
        Object.keys(slots).forEach(function(key) {
            var entry = slots[key];
            var slot = parseInt(key, 10);
            if (!entry || typeof entry !== 'object' || Number(entry.solved) !== 1 || !(slot > 0)) {
                return;
            }
            var machine = machineForSlot(slot, mechanics);
            if (!machine) {
                return;
            }
            tamed.push({
                slot: slot,
                machine: machine,
                since: Number(entry.solvedat || entry.lastsubmitted || 0),
            });
        });
        tamed.sort(function(a, b) {
            return (a.since - b.since) || (a.slot - b.slot);
        });
        return tamed;
    }

    /**
     * The companions walking with the hero: the last n tamed encounters, oldest first.
     *
     * A new companion pushes out the oldest visible one; the ones in between keep their places.
     *
     * @param {Array} tamed The result of tamedEncounters().
     * @param {number} limit The design's limit.
     * @returns {Array} At most limit encounters.
     */
    function visibleCompanions(tamed, limit) {
        var n = LIMITS.indexOf(limit) === -1 ? DEFAULT_LIMIT : limit;
        return tamed.slice(Math.max(0, tamed.length - n));
    }

    /**
     * The hero's development stage for a number of tamed encounters.
     *
     * Stages are declared with ascending thresholds; the highest one reached applies. The stage
     * changes only how the hero looks - never what a question asks or how it is marked.
     *
     * @param {number} count Tamed encounters.
     * @param {Object} mechanics The design's mechanics.
     * @returns {Object|null} The stage, or null when the design declares none.
     */
    function stageFor(count, mechanics) {
        var stages = mechanics && Array.isArray(mechanics.stages) ? mechanics.stages : [];
        var reached = null;
        stages.forEach(function(stage) {
            if (count >= Number(stage.minsolved || 0)) {
                reached = stage;
            }
        });
        return reached;
    }

    /**
     * The world (background) of a scene: the declared worlds in order, a level each, or by slot.
     *
     * @param {number} index Zero-based level index.
     * @param {Object} mechanics The design's mechanics.
     * @returns {Object|null} The world.
     */
    function worldFor(index, mechanics) {
        var worlds = mechanics && Array.isArray(mechanics.worlds) ? mechanics.worlds : [];
        if (!worlds.length) {
            return null;
        }
        return worlds[Math.max(0, index) % worlds.length];
    }

    /**
     * The CSS for one sprite sequence: frame size, strip position and a stepped animation.
     *
     * Reduced motion shows the sequence's first frame and no animation.
     *
     * @param {Object} sequence The sequence: frames, fps, loop, frameWidth, frameHeight.
     * @param {boolean} reducedMotion Whether the user asked for reduced motion.
     * @returns {Object} Style properties and the animation shorthand ('' when none).
     */
    function sequenceStyle(sequence, reducedMotion) {
        var frames = Math.max(1, Math.min(64, parseInt(sequence && sequence.frames, 10) || 1));
        var fps = Math.max(1, Math.min(60, Number(sequence && sequence.fps) || 8));
        var width = Number(sequence && sequence.frameWidth) || 0;
        var height = Number(sequence && sequence.frameHeight) || 0;
        var animation = '';
        if (!reducedMotion && frames > 1) {
            // With jump-none: N positions from the first frame to the last, one per frame.
            animation = 'smg-sprite-strip ' + (frames / fps).toFixed(3) + 's steps(' + frames + ', jump-none) '
                + (sequence.loop === false ? '1 forwards' : 'infinite');
        }
        return {
            width: width,
            height: height,
            frames: frames,
            stripWidth: width * frames,
            animation: animation,
        };
    }

    /**
     * The server's decision about tamed encounters, with the machine definitions to draw them.
     *
     * The server decides which encounters are tamed, in which order, which walk with the hero and
     * which stage the hero has reached (companion_service, issue #30): this only looks up the
     * definitions the drawing needs. An encounter whose machine the design no longer declares is
     * left out of the drawing - it stays tamed on the server.
     *
     * @param {Object|null} state The "companions" part of the profile export.
     * @param {Object} mechanics The design's mechanics.
     * @returns {Object|null} tamed, visible (each {slot, machine, since, encounter}), count, limit,
     *     stage (definition or null); null when the server sent nothing.
     */
    function fromServer(state, mechanics) {
        var enc = encountersOf(mechanics);
        if (!enc || !state || !Array.isArray(state.tamed)) {
            return null;
        }
        var byid = {};
        enc.machines.forEach(function(machine) {
            byid[machine.id] = machine;
        });
        var map = function(list) {
            return (list || []).filter(function(t) {
                return byid[t.machine];
            }).map(function(t) {
                return {slot: Number(t.slot), machine: byid[t.machine], since: Number(t.order), encounter: String(t.encounter)};
            });
        };
        var stages = Array.isArray(mechanics.stages) ? mechanics.stages : [];
        return {
            tamed: map(state.tamed),
            visible: map(state.visible),
            count: Number(state.count) || 0,
            limit: LIMITS.indexOf(Number(state.limit)) === -1 ? DEFAULT_LIMIT : Number(state.limit),
            stage: stages.filter(function(stage) {
                return stage.id === state.stage;
            })[0] || null,
        };
    }

    return {
        fromServer: fromServer,
        LIMITS: LIMITS,
        DEFAULT_LIMIT: DEFAULT_LIMIT,
        encountersOf: encountersOf,
        machineForSlot: machineForSlot,
        limitOf: limitOf,
        tamedEncounters: tamedEncounters,
        visibleCompanions: visibleCompanions,
        stageFor: stageFor,
        worldFor: worldFor,
        sequenceStyle: sequenceStyle,
    };
});

<?php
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

namespace local_stackmathgame\local\service;

/**
 * What a player's browser may store in its profile, and nothing more (issue #21).
 *
 * The progress endpoints take no score, XP or currency deltas and never merge client JSON into
 * the profile; otherwise a player could post {"slots":{"3":{"solved":true}}} or xpdelta=100000
 * and the server would store it as earned. Rewards and the solved/fraction record
 * belong to the server: they are written only by submit_answer, after the question engine has
 * marked the answer (see profile_service::apply_progress callers).
 *
 * The browser keeps a small amount of presentation state (the last scene shown, the last status
 * line, a submission counter). That state lives in its own namespace, CLIENT_KEY, inside each of
 * the three JSON fields, so nothing the server reads for decisions can be reached from it. Even
 * there it is checked strictly: an object of at most MAX_KEYS flat entries, lowercase keys,
 * scalar values, and none of the names the server uses for authoritative data. A patch that
 * breaks any of these rules is refused whole, never trimmed - a silently trimmed patch would let
 * a broken or hostile client believe it had stored something.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class client_state {
    /** @var string The namespace inside progressjson/flagsjson/statsjson the client may write. */
    public const CLIENT_KEY = 'client';

    /** @var int Largest accepted patch, in bytes of JSON. */
    public const MAX_BYTES = 2048;

    /** @var int Most entries a patch may carry. */
    public const MAX_KEYS = 16;

    /** @var int Most entries the stored client namespace of one field may hold, across patches. */
    public const MAX_STORED_KEYS = 32;

    /** @var int Largest the stored client namespace of one field may grow, in bytes of JSON. */
    public const MAX_STORED_BYTES = 4096;

    /** @var int Longest accepted string value. */
    public const MAX_STRING = 255;

    /** @var string[] Names the server uses for authoritative data; never accepted from a client. */
    public const RESERVED = [
        'slots', 'nodes', 'quizzes', 'quests', 'solved', 'fraction', 'state', 'score', 'xp',
        'levelno', 'level', 'softcurrency', 'hardcurrency', 'currency', 'rewards', 'reward',
        'mark', 'grade', 'attempts', 'stash', 'items', self::CLIENT_KEY,
    ];

    /** @var string[] Event types a client may log; everything else is the server's to write. */
    public const EVENTTYPES = ['progress_saved', 'frontend_progress_sync'];

    /**
     * Decode and check one client patch.
     *
     * @param string $json The JSON the client sent.
     * @param string $field The parameter name, for the error message.
     * @return array The flat, checked patch (possibly empty).
     * @throws \invalid_parameter_exception When the patch breaks any rule.
     */
    public static function parse(string $json, string $field): array {
        $json = trim($json);
        if ($json === '{}') {
            return [];
        }
        // Nothing and an empty list are not "no change": a client that sends them is not the
        // client this endpoint was written for, and saying so beats guessing what it meant.
        if ($json === '') {
            throw self::refuse($field, 'empty - send {} for no change');
        }
        if (strlen($json) > self::MAX_BYTES) {
            throw self::refuse($field, 'too large');
        }
        // Decoded once as objects first: only that tells "{}" from "[]" - as arrays both are [].
        $object = json_decode($json);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw self::refuse($field, 'not a JSON object');
        }
        if (is_array($object)) {
            throw self::refuse($field, 'a list, not an object');
        }
        if (!$object instanceof \stdClass) {
            throw self::refuse($field, 'not a JSON object');
        }
        $decoded = json_decode($json, true);
        if (count($decoded) > self::MAX_KEYS) {
            throw self::refuse($field, 'too many entries');
        }
        $clean = [];
        foreach ($decoded as $key => $value) {
            $key = (string)$key;
            if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key)) {
                throw self::refuse($field, 'invalid key');
            }
            if (in_array($key, self::RESERVED, true)) {
                throw self::refuse($field, "'{$key}' is set by the server only");
            }
            if (is_string($value)) {
                if (\core_text::strlen($value) > self::MAX_STRING) {
                    throw self::refuse($field, "'{$key}' is too long");
                }
                $clean[$key] = clean_param($value, PARAM_TEXT);
            } else if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                if (is_float($value) && !is_finite($value)) {
                    throw self::refuse($field, "'{$key}' is not a number");
                }
                $clean[$key] = $value;
            } else {
                throw self::refuse($field, "'{$key}' is not a plain value");
            }
        }
        return $clean;
    }

    /**
     * Check the client namespace of one field as it would be stored after a patch.
     *
     * One patch is small, but patches add up: without a cap on the stored total, a client could
     * grow its namespace - and the profile row every request reads - by sending new keys over
     * and over. Checked under the profile lock, against the merged result, so two requests
     * cannot both pass on the same remaining room.
     *
     * @param array $stored The merged client namespace.
     * @param string $field The parameter name, for the error message.
     * @throws \invalid_parameter_exception When the total breaks a limit.
     */
    public static function require_stored_within_limits(array $stored, string $field): void {
        if (count($stored) > self::MAX_STORED_KEYS) {
            throw self::refuse($field, 'too many entries stored');
        }
        if (strlen(json_encode($stored, JSON_UNESCAPED_UNICODE)) > self::MAX_STORED_BYTES) {
            throw self::refuse($field, 'too much stored');
        }
    }

    /**
     * Refuse client-sent rewards: only the server pays out.
     *
     * @param array $deltas Map of parameter name to the value sent.
     * @throws \invalid_parameter_exception When any delta is not zero.
     */
    public static function require_no_rewards(array $deltas): void {
        foreach ($deltas as $name => $value) {
            if ((int)$value !== 0) {
                throw new \invalid_parameter_exception(
                    get_string('err_clientreward', 'local_stackmathgame', $name)
                );
            }
        }
    }

    /**
     * Refuse an event type the client may not log.
     *
     * @param string $eventtype The event type.
     * @throws \invalid_parameter_exception When it is not one of EVENTTYPES.
     */
    public static function require_client_eventtype(string $eventtype): void {
        if (!in_array($eventtype, self::EVENTTYPES, true)) {
            throw new \invalid_parameter_exception(
                get_string('err_clienteventtype', 'local_stackmathgame', $eventtype)
            );
        }
    }

    /**
     * The exception for a refused patch.
     *
     * @param string $field The parameter name.
     * @param string $reason Why.
     * @return \invalid_parameter_exception The exception.
     */
    private static function refuse(string $field, string $reason): \invalid_parameter_exception {
        return new \invalid_parameter_exception(
            get_string('err_clientstate', 'local_stackmathgame', (object)['field' => $field, 'reason' => $reason])
        );
    }
}

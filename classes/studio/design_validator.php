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

/**
 * Design ZIP validator for local_stackmathgame.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\studio;

use local_stackmathgame\local\packaging\design_assets;

/**
 * Validates the structure and content of a design ZIP bundle before import.
 *
 * A valid design ZIP must contain:
 *   - manifest.json with keys: name, slug, modecomponent, version (int >= 1)
 *
 * Optional but validated if present:
 *   - narrative.json   valid JSON object
 *   - ui.json          valid JSON object
 *   - mechanics.json   valid JSON object
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class design_validator {
    /** Minimum required manifest keys. */
    const MANIFEST_REQUIRED = ['name', 'slug', 'modecomponent', 'version'];

    /** Optional JSON payload files in the ZIP. */
    const OPTIONAL_JSON_FILES = ['narrative.json', 'ui.json', 'mechanics.json'];

    /**
     * Validate a ZIP file path and return a list of errors.
     *
     * Returns an empty array when the ZIP is valid. Each error is a
     * human-readable string suitable for display to the user.
     *
     * @param string $zippath Absolute filesystem path to the ZIP file.
     * @return string[] Array of error messages (empty = valid).
     */
    public static function validate_zip(string $zippath): array {
        $errors = [];

        if (!is_readable($zippath)) {
            return [design_assets::error('unreadable', basename($zippath))];
        }
        if (!class_exists(\ZipArchive::class)) {
            return [design_assets::error('nozip')];
        }
        // Bounded before anything is opened or inflated (issue #25, AK04).
        if (filesize($zippath) > design_assets::MAX_PACKAGE_BYTES) {
            return [design_assets::error('packagetoolarge', display_size(design_assets::MAX_PACKAGE_BYTES))];
        }

        $zip = new \ZipArchive();
        $result = $zip->open($zippath, \ZipArchive::RDONLY);
        if ($result !== true) {
            return [design_assets::error('notazip', $result)];
        }
        if ($zip->numFiles > design_assets::MAX_ENTRIES) {
            $zip->close();
            return [design_assets::error('toomanyentries', design_assets::MAX_ENTRIES)];
        }

        if ($zip->statName('manifest.json') === false) {
            $zip->close();
            return [design_assets::error('nomanifest')];
        }
        $manifest = design_assets::read_json($zip, 'manifest.json', $errors);
        if ($manifest === null) {
            $zip->close();
            return $errors ?: [design_assets::error('jsoninvalid', 'manifest.json')];
        }

        foreach (self::MANIFEST_REQUIRED as $key) {
            if (!isset($manifest[$key]) || !is_scalar($manifest[$key]) || (string)$manifest[$key] === '') {
                $errors[] = design_assets::error('manifestfield', $key);
            }
        }
        if (isset($manifest['version']) && (int)$manifest['version'] < 1) {
            $errors[] = design_assets::error('manifestversion');
        }
        if (isset($manifest['modecomponent']) && clean_param((string)$manifest['modecomponent'], PARAM_COMPONENT) === '') {
            $errors[] = design_assets::error('manifestmode');
        }

        $decoded = [];
        foreach (self::OPTIONAL_JSON_FILES as $filename) {
            $decoded[$filename] = design_assets::read_json($zip, $filename, $errors);
        }
        // Declarative encounters (issue #30): checked here like the artwork, so a design that
        // names an asset it does not ship or an impossible sprite geometry never reaches a player.
        $assetkeys = array_map('strval', array_keys((array)($manifest['assetslots'] ?? [])));
        $mechanics = (array)($decoded['mechanics.json'] ?? []);
        foreach (\local_stackmathgame\local\service\encounter_schema::validate($mechanics, $assetkeys) as $problem) {
            $errors[] = design_assets::error('mechanics', $problem);
        }

        // The artwork: every declared file present, of an allowed type, within size, and - for
        // SVG - free of script. A package that passes here stores completely or not at all.
        $errors = array_merge($errors, design_assets::validate($zip, $manifest));

        $zip->close();
        return $errors;
    }

    /**
     * Return true when the ZIP has no validation errors.
     *
     * @param string $zippath Absolute filesystem path to the ZIP file.
     * @return bool
     */
    public static function is_valid(string $zippath): bool {
        return empty(self::validate_zip($zippath));
    }
}

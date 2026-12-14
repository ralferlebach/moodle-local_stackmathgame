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
 * ZIP design bundle importer for local_stackmathgame.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\studio;

use local_stackmathgame\game\theme_manager;
use local_stackmathgame\local\packaging\design_assets;
use local_stackmathgame\studio\design_validator;

/**
 * Imports zipped design bundles into the local_stackmathgame_design table.
 *
 * Contract (issue #25):
 *  - the package is checked whole before anything is written (design_validator): sizes, entry
 *    count, JSON depth and every declared asset, with limits applied before content is inflated;
 *  - the design row and its artwork are replaced in one database transaction: a failure part-way
 *    - an unreadable file, a storage error - leaves the previous design and its files as they
 *    were;
 *  - what design_exporter writes, this reads: assetslots, sprites and thumbnail in manifest.json,
 *    so export → import reproduces the artwork and geometry.
 * Messages are language strings (designimport_*) and name entries of the package, never paths of
 * the server.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class theme_importer {
    /**
     * Process an uploaded ZIP draft file and create or update a design record.
     *
     * @return array{success: bool, designid: int|null, error: string|null}
     */
    public static function process_upload(): array {
        global $USER;

        $draftid = optional_param('importzip', 0, PARAM_INT);
        $files = $draftid ? get_file_storage()->get_area_files(
            \context_user::instance($USER->id)->id,
            'user',
            'draft',
            $draftid,
            'id',
            false
        ) : [];
        if (!$files) {
            return self::fail(design_assets::error('nofile'));
        }
        $file = reset($files);
        if ($file->get_filesize() > design_assets::MAX_PACKAGE_BYTES) {
            return self::fail(design_assets::error('packagetoolarge', display_size(design_assets::MAX_PACKAGE_BYTES)));
        }
        $tmpzippath = make_request_directory() . '/package.zip';
        $file->copy_content_to($tmpzippath);
        return self::import_file($tmpzippath, $file->get_filename());
    }

    /**
     * Import a package file.
     *
     * @param string $zippath The package on disk.
     * @param string $filename The name it was uploaded as.
     * @return array{success: bool, designid: int|null, error: string|null}
     */
    public static function import_file(string $zippath, string $filename): array {
        global $DB, $USER;

        $errors = design_validator::validate_zip($zippath);
        if ($errors) {
            return self::fail(implode(' ', $errors));
        }
        $zip = new \ZipArchive();
        if ($zip->open($zippath, \ZipArchive::RDONLY) !== true) {
            return self::fail(design_assets::error('notazip', 0));
        }
        $readerrors = [];
        $manifest = design_assets::read_json($zip, 'manifest.json', $readerrors) ?? [];
        $payloads = [];
        $files = ['narrative.json' => 'narrativejson', 'ui.json' => 'uijson', 'mechanics.json' => 'mechanicsjson'];
        foreach ($files as $entry => $field) {
            $decoded = design_assets::read_json($zip, $entry, $readerrors);
            $payloads[$field] = json_encode((object)($decoded ?? []), JSON_UNESCAPED_UNICODE);
        }
        if ($readerrors) {
            $zip->close();
            return self::fail(implode(' ', $readerrors));
        }

        // The manifest names the design, not the file it happened to be uploaded as: a package
        // renamed on its way to the site ("rpg_fantasy (1).zip") must still update the same design.
        $slug = clean_param((string)($manifest['slug'] ?? $manifest['designslug'] ?? ''), PARAM_ALPHANUMEXT);
        if ($slug === '') {
            $slug = clean_param(
                str_replace([' ', '-'], '_', strtolower(pathinfo($filename, PATHINFO_FILENAME))),
                PARAM_ALPHANUMEXT
            ) ?: 'imported_' . time();
        }
        $name = clean_param(
            (string)($manifest['name'] ?? $manifest['displayname'] ?? ucwords(str_replace('_', ' ', $slug))),
            PARAM_TEXT
        );
        $modecomponent = clean_param((string)($manifest['modecomponent'] ?? ''), PARAM_COMPONENT);
        if ($modecomponent === '') {
            $zip->close();
            return self::fail(design_assets::error('manifestmode'));
        }
        $existing = $DB->get_record('local_stackmathgame_design', ['slug' => $slug]);
        if ($existing && !empty($existing->isbundled)) {
            $zip->close();
            return self::fail(design_assets::error('bundled'));
        }

        $now = time();
        $record = [
            'name'           => $name,
            'modecomponent'  => $modecomponent,
            'description'    => clean_param((string)($manifest['description'] ?? ''), PARAM_TEXT),
            'versioncode'    => max(1, (int)($manifest['versioncode'] ?? 1)),
            'isactive'       => 1,
            'importmetajson' => json_encode([
                'origin'   => 'upload',
                'filename' => clean_param($filename, PARAM_FILE),
                'imported' => $now,
                'schema'   => (int)($manifest['version'] ?? 1),
            ], JSON_UNESCAPED_UNICODE),
            'timemodified'   => $now,
            'modifiedby'     => (int)$USER->id,
        ] + $payloads;

        $transaction = $DB->start_delegated_transaction();
        try {
            if ($existing) {
                $designid = (int)$existing->id;
                $DB->update_record('local_stackmathgame_design', (object)(['id' => $designid] + $record));
            } else {
                $designid = (int)$DB->insert_record('local_stackmathgame_design', (object)($record + [
                    'slug'              => $slug,
                    'isbundled'         => 0,
                    'assetmanifestjson' => '{}',
                    'timecreated'       => $now,
                    'createdby'         => (int)$USER->id,
                ]));
            }
            $stored = design_assets::store($zip, $manifest, $designid);
            $DB->set_field(
                'local_stackmathgame_design',
                'assetmanifestjson',
                json_encode($stored, JSON_UNESCAPED_UNICODE),
                ['id' => $designid]
            );
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $zip->close();
            try {
                $transaction->rollback($e);
            } catch (\Throwable $rolledback) {
                // The rollback rethrows; the design and its files are back as they were.
                debugging('local_stackmathgame design import rolled back: ' . $rolledback->getMessage(), DEBUG_DEVELOPER);
            }
            return self::fail(design_assets::error('storefailed'));
        }
        $zip->close();
        design_assets::discard_previous($designid);

        theme_manager::purge_cache();
        return ['success' => true, 'designid' => $designid, 'error' => null];
    }

    /**
     * A failed import's result.
     *
     * @param string $error The message.
     * @return array The result.
     */
    private static function fail(string $error): array {
        return ['success' => false, 'designid' => null, 'error' => $error];
    }
}

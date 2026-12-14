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
 * Studio-facing design management helper.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\studio;

use local_stackmathgame\game\theme_manager;
use local_stackmathgame\local\packaging\package_registry;

/**
 * Studio-facing design listing and persistence helper.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class theme_manager_studio {
    /** @var int Designs per gallery page (issue #27). */
    const GALLERY_PERPAGE = 24;

    /**
     * One page of active designs for the studio gallery, with the total.
     *
     * Only the columns the gallery shows are read - not the package JSON - and only one page of
     * them, so the gallery's cost does not grow with every design and column (issue #27).
     *
     * @param int $page Zero-based page.
     * @param int $perpage Designs per page.
     * @return array [designs, total].
     */
    public static function export_page(int $page = 0, int $perpage = self::GALLERY_PERPAGE): array {
        global $DB;

        $total = $DB->count_records('local_stackmathgame_design', ['isactive' => 1]);
        $records = $DB->get_records(
            'local_stackmathgame_design',
            ['isactive' => 1],
            'name ASC, id ASC',
            'id, name, slug, modecomponent, description, isbundled, isactive, assetmanifestjson',
            max(0, $page) * $perpage,
            $perpage
        );
        $designs = [];
        foreach ($records as $design) {
            $designs[] = self::gallery_entry($design);
        }
        return [$designs, $total];
    }

    /**
     * Export all active designs for the studio gallery.
     *
     * @return array<int, array<string, mixed>> Array of design export arrays.
     */
    public static function export_all(): array {
        return array_map([self::class, 'gallery_entry'], theme_manager::get_all_enabled());
    }

    /**
     * One design as the gallery shows it.
     *
     * @param \stdClass $design The design record.
     * @return array The entry.
     */
    private static function gallery_entry(\stdClass $design): array {
        $record = json_decode((string)($design->assetmanifestjson ?? '{}'), true) ?: [];
        if (($record['source'] ?? '') === 'upload') {
            $assets = \local_stackmathgame\local\packaging\design_assets::runtime_assets($design);
        } else {
            $assets = package_registry::build_runtime_assets((string)$design->modecomponent, (string)$design->slug);
        }
        return [
            'id'            => (int)$design->id,
            'name'          => (string)$design->name,
            'slug'          => (string)$design->slug,
            'modecomponent' => (string)$design->modecomponent,
            'description'   => (string)($design->description ?? ''),
            'isbundled'     => !empty($design->isbundled),
            'isactive'      => !empty($design->isactive),
            'thumbnailurl'  => (string)($assets['thumbnail'] ?? ''),
            'canexport'     => true,
        ];
    }

    /**
     * Export a single design record for the studio edit form.
     *
     * @param int $designid The design record ID.
     * @return array<string, mixed>|null The design export array, or null if not found.
     */
    public static function export_one(int $designid): ?array {
        global $DB;
        $design = $DB->get_record('local_stackmathgame_design', ['id' => $designid]);
        if (!$design) {
            return null;
        }
        $runtimeassets = package_registry::build_runtime_assets(
            (string)$design->modecomponent,
            (string)$design->slug
        );
        return [
            'id'               => (int)$design->id,
            'name'             => (string)$design->name,
            'slug'             => (string)$design->slug,
            'modecomponent'    => (string)$design->modecomponent,
            'description'      => (string)($design->description ?? ''),
            'isbundled'        => !empty($design->isbundled),
            'isactive'         => !empty($design->isactive),
            'narrativejson'    => (string)($design->narrativejson ?? '{}'),
            'uijson'           => (string)($design->uijson ?? '{}'),
            'mechanicsjson'    => (string)($design->mechanicsjson ?? '{}'),
            'assetmanifestjson' => (string)($design->assetmanifestjson ?? '{}'),
            'thumbnailurl'     => (string)($runtimeassets['thumbnail'] ?? ''),
            'canexport'        => true,
        ];
    }

    /**
     * Persist a design record from studio form data.
     *
     * @param array $data Form data array (id, name, slug, modecomponent, isactive,
     *                    description, narrativejson, uijson, mechanicsjson, assetmanifestjson).
     * @return int The design record ID.
     */
    public static function save_from_form(array $data): int {
        global $DB, $USER;

        $now = time();
        $id  = (int)($data['id'] ?? 0);

        if ($id > 0) {
            $record = $DB->get_record('local_stackmathgame_design', ['id' => $id], '*', MUST_EXIST);
            $record->name             = clean_param((string)($data['name'] ?? ''), PARAM_TEXT);
            $record->slug             = clean_param((string)($data['slug'] ?? ''), PARAM_ALPHANUMEXT);
            $record->modecomponent    = clean_param((string)($data['modecomponent'] ?? ''), PARAM_COMPONENT);
            $record->isactive         = empty($data['isactive']) ? 0 : 1;
            $record->description      = clean_param((string)($data['description'] ?? ''), PARAM_TEXT);
            $record->narrativejson    = (string)($data['narrativejson'] ?? '{}');
            $record->uijson           = (string)($data['uijson'] ?? '{}');
            $record->mechanicsjson    = (string)($data['mechanicsjson'] ?? '{}');
            $record->assetmanifestjson = (string)($data['assetmanifestjson'] ?? '{}');
            $record->timemodified     = $now;
            $record->modifiedby       = (int)$USER->id;
            $DB->update_record('local_stackmathgame_design', $record);
        } else {
            $slug = clean_param(
                (string)($data['slug'] ?? 'design_' . time()),
                PARAM_ALPHANUMEXT
            );
            $id = (int)$DB->insert_record('local_stackmathgame_design', (object)[
                'name'             => clean_param((string)($data['name'] ?? ''), PARAM_TEXT),
                'slug'             => $slug,
                'modecomponent'    => clean_param((string)($data['modecomponent'] ?? ''), PARAM_COMPONENT),
                'isactive'         => empty($data['isactive']) ? 0 : 1,
                'isbundled'        => 0,
                'versioncode'      => 1,
                'description'      => clean_param((string)($data['description'] ?? ''), PARAM_TEXT),
                'narrativejson'    => (string)($data['narrativejson'] ?? '{}'),
                'uijson'           => (string)($data['uijson'] ?? '{}'),
                'mechanicsjson'    => (string)($data['mechanicsjson'] ?? '{}'),
                'assetmanifestjson' => (string)($data['assetmanifestjson'] ?? '{}'),
                'importmetajson'   => json_encode(['origin' => 'studio'], JSON_UNESCAPED_UNICODE),
                'timecreated'      => $now,
                'timemodified'     => $now,
                'createdby'        => (int)$USER->id,
                'modifiedby'       => (int)$USER->id,
            ]);
        }

        theme_manager::purge_cache();
        return $id;
    }
}

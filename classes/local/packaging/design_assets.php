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

namespace local_stackmathgame\local\packaging;

/**
 * The artwork of design packages uploaded through the Game Design Studio.
 *
 * A bundled design keeps its artwork in the plugin directory. An uploaded one keeps it in Moodle's
 * file storage, one file area per design, and Moodle serves it through pluginfile.php - so a design
 * can bring artwork that may be used on a site but not shipped with the plugin, it survives plugin
 * upgrades, and nothing is ever fetched from anywhere else at runtime.
 *
 * Files are stored under their asset key, not their original name: names inside a package are
 * whatever the artist chose, and two keys pointing at the same file, or a name with a path in it,
 * must not decide what ends up on disk.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class design_assets {
    /** File area holding the artwork of uploaded designs; the item id is the design id. */
    const FILEAREA = 'designasset';

    /** File area holding the previous artwork while a replacement is in progress. */
    const FILEAREA_PREVIOUS = 'designassetprev';

    /** Extensions an asset may have. */
    const ALLOWED_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'];

    /** Largest single asset, in bytes. */
    const MAX_FILE_BYTES = 20 * 1024 * 1024;

    /** Largest total of all assets in one package, in bytes. */
    const MAX_TOTAL_BYTES = 100 * 1024 * 1024;

    /** Largest JSON file in a package (manifest, narrative, ui, mechanics), in bytes. */
    const MAX_JSON_BYTES = 1024 * 1024;

    /** Deepest nesting a package's JSON may have. */
    const MAX_JSON_DEPTH = 32;

    /** Most entries a package may hold. */
    const MAX_ENTRIES = 500;

    /** Largest uploaded package file, in bytes. */
    const MAX_PACKAGE_BYTES = 120 * 1024 * 1024;

    /** Largest SVG, which is read whole to be checked for script. */
    const MAX_SVG_BYTES = 2 * 1024 * 1024;

    /**
     * A localised package error.
     *
     * @param string $key The string key after "designimport_".
     * @param mixed $a Placeholder data.
     * @return string The message.
     */
    public static function error(string $key, $a = null): string {
        return get_string('designimport_' . $key, 'local_stackmathgame', $a);
    }

    /**
     * Read one entry of a package, never more than its limit (issue #25, AK04/AK05).
     *
     * The declared size in the ZIP directory is checked before anything is inflated, and the
     * entry is then read as a stream that stops one byte past what it declared: an entry whose
     * directory understates its size (a crafted or damaged package) is refused after at most
     * limit + 1 bytes, not after inflating whatever it really holds. The checksum is compared as
     * well, so a damaged entry is refused instead of being stored damaged. libzip's own complaints
     * about a damaged entry are taken as that refusal, not passed on as PHP warnings.
     *
     * @param \ZipArchive $zip The open package.
     * @param string $name The entry.
     * @param int $limit Bytes allowed.
     * @return string|null The content; null when absent, unreadable or over the limit.
     */
    public static function read_limited(\ZipArchive $zip, string $name, int $limit): ?string {
        $stat = $zip->statName($name);
        if ($stat === false || (int)$stat['size'] > $limit) {
            return null;
        }
        $declared = (int)$stat['size'];
        $failed = false;
        set_error_handler(static function () use (&$failed): bool {
            $failed = true;
            return true;
        });
        try {
            $stream = $zip->getStream($name);
            if ($stream === false) {
                return null;
            }
            $content = '';
            while (!$failed && !feof($stream)) {
                // Never ask for more than one byte past the declared size.
                $chunk = fread($stream, min(65536, $declared + 1 - strlen($content)));
                if ($chunk === false) {
                    $failed = true;
                    break;
                }
                $content .= $chunk;
                if (strlen($content) > $declared) {
                    $failed = true;
                    break;
                }
                if ($chunk === '') {
                    break;
                }
            }
            fclose($stream);
        } finally {
            restore_error_handler();
        }
        if (
            $failed || strlen($content) !== $declared
                || (crc32($content) & 0xFFFFFFFF) !== ((int)$stat['crc'] & 0xFFFFFFFF)
        ) {
            return null;
        }
        return $content;
    }

    /**
     * Decode a JSON entry within the size and depth limits.
     *
     * @param \ZipArchive $zip The open package.
     * @param string $name The entry.
     * @param string[] $errors Collects the problem, when there is one.
     * @return array|null The decoded object; null when absent or refused.
     */
    public static function read_json(\ZipArchive $zip, string $name, array &$errors): ?array {
        $stat = $zip->statName($name);
        if ($stat === false) {
            return null;
        }
        if ((int)$stat['size'] > self::MAX_JSON_BYTES) {
            $errors[] = self::error('jsontoolarge', (object)['file' => $name, 'max' => display_size(self::MAX_JSON_BYTES)]);
            return null;
        }
        $raw = self::read_limited($zip, $name, self::MAX_JSON_BYTES);
        if ($raw === null) {
            $errors[] = self::error('unreadable', $name);
            return null;
        }
        $decoded = json_decode($raw, true, self::MAX_JSON_DEPTH);
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            $errors[] = self::error('jsoninvalid', $name);
            return null;
        }
        return $decoded;
    }

    /**
     * The asset keys of a manifest with their package paths, the thumbnail included.
     *
     * @param array $manifest The decoded manifest.
     * @return array Key => relative path.
     */
    public static function declared(array $manifest): array {
        $slots = [];
        foreach ((array)($manifest['assetslots'] ?? []) as $key => $relative) {
            $slots[(string)$key] = (string)$relative;
        }
        if (!empty($manifest['thumbnail']) && !isset($slots['thumbnail'])) {
            $slots['thumbnail'] = (string)$manifest['thumbnail'];
        }
        return $slots;
    }

    /**
     * Check the asset part of a package: every declared file present, allowed, safe and in bounds.
     *
     * @param \ZipArchive $zip The open package.
     * @param array $manifest The decoded manifest.
     * @return string[] Human-readable problems; empty when the assets are acceptable.
     */
    public static function validate(\ZipArchive $zip, array $manifest): array {
        $errors = [];
        $total = 0;
        $slots = self::declared($manifest);

        foreach ($slots as $key => $relative) {
            if (clean_param($key, PARAM_ALPHANUMEXT) !== $key || $key === '') {
                $errors[] = self::error('assetkey', $key);
                continue;
            }
            $outside = $relative === '' || strpos($relative, '..') !== false
                || $relative[0] === '/' || strpos($relative, '\\') !== false;
            if ($outside) {
                $errors[] = self::error('assetoutside', (object)['key' => $key, 'path' => $relative]);
                continue;
            }
            $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
            if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
                $errors[] = self::error('assettype', (object)['key' => $key, 'ext' => $ext]);
                continue;
            }
            $stat = $zip->statName($relative);
            if ($stat === false) {
                $errors[] = self::error('assetmissing', (object)['key' => $key, 'path' => $relative]);
                continue;
            }
            $total += (int)$stat['size'];
            if ((int)$stat['size'] > self::MAX_FILE_BYTES) {
                $errors[] = self::error('assettoolarge', (object)['key' => $key, 'max' => display_size(self::MAX_FILE_BYTES)]);
                continue;
            }
            if ($ext === 'svg') {
                // A known overrun is not read at all (AK05): the size is checked before the
                // content is inflated, and the read is capped in case the directory lies.
                $content = self::read_limited($zip, $relative, self::MAX_SVG_BYTES);
                if ($content === null) {
                    $errors[] = self::error('assettoolarge', (object)['key' => $key, 'max' => display_size(self::MAX_SVG_BYTES)]);
                } else if (!self::svg_is_safe($content)) {
                    $errors[] = self::error('svgunsafe', $key);
                }
            }
        }
        if ($total > self::MAX_TOTAL_BYTES) {
            $errors[] = self::error('assetstotal', display_size(self::MAX_TOTAL_BYTES));
        }

        foreach ((array)($manifest['sprites'] ?? []) as $key => $meta) {
            if (!array_key_exists((string)$key, $slots)) {
                $errors[] = self::error('spriteorphan', (string)$key);
                continue;
            }
            $meta = (array)$meta;
            foreach (['frames', 'framewidth', 'frameheight', 'frameduration'] as $field) {
                if (!isset($meta[$field]) || (int)$meta[$field] < 1) {
                    $errors[] = self::error('spritefield', (object)['key' => (string)$key, 'field' => $field]);
                }
            }
        }
        return $errors;
    }

    /**
     * Report whether an SVG is free of anything that could run.
     *
     * The file is served from the site's own domain, where script inside an image is script on
     * the site. Artwork has no need for any of it, so anything that looks like it is refused
     * rather than cleaned: a cleaner that misses one form is worse than a refusal the author can
     * act on.
     *
     * @param string $content The SVG source.
     * @return bool True when no script, handler or script URL is present.
     */
    public static function svg_is_safe(string $content): bool {
        $patterns = [
            '/<\s*script\b/i',
            '/\son[a-z]+\s*=/i',
            '/javascript\s*:/i',
            '/<\s*foreignObject\b/i',
            '/<!ENTITY/i',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $content)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Replace a design's stored artwork with the files of a package.
     *
     * Run inside the importer's transaction: the old files' records are removed and the new ones
     * written in the same database transaction as the design row, so a failure part-way leaves
     * the previous artwork in place (issue #25, AK03). A declared file that cannot be read is a
     * failure, never a silent gap.
     *
     * @param \ZipArchive $zip The open, already validated package.
     * @param array $manifest The decoded manifest.
     * @param int $designid The design the artwork belongs to.
     * @return array What was stored: ['assetslots' => key => filename, 'sprites' => key => geometry].
     * @throws \moodle_exception When a declared file cannot be read.
     */
    public static function store(\ZipArchive $zip, array $manifest, int $designid): array {
        $fs = get_file_storage();
        $context = \context_system::instance();
        // Keep a reference to the current files before removing them. Moodle moves a file's
        // content out of the file store as soon as its last record is deleted, and a rollback
        // brings the record back but not the content - the design would point at files that are
        // gone. With a second record on the same content, deleting the first does not move it.
        // discard_previous() drops these copies once the import has committed.
        $fs->delete_area_files($context->id, 'local_stackmathgame', self::FILEAREA_PREVIOUS, $designid);
        foreach ($fs->get_area_files($context->id, 'local_stackmathgame', self::FILEAREA, $designid, 'id', false) as $old) {
            $fs->create_file_from_storedfile(['filearea' => self::FILEAREA_PREVIOUS], $old);
        }
        $fs->delete_area_files($context->id, 'local_stackmathgame', self::FILEAREA, $designid);

        $stored = [];
        foreach (self::declared($manifest) as $key => $relative) {
            $content = self::read_limited($zip, $relative, self::MAX_FILE_BYTES);
            if ($content === null) {
                throw new \moodle_exception('designimport_unreadable', 'local_stackmathgame', '', $relative);
            }
            $filename = $key . '.' . strtolower(pathinfo($relative, PATHINFO_EXTENSION));
            $fs->create_file_from_string([
                'contextid' => $context->id,
                'component' => 'local_stackmathgame',
                'filearea' => self::FILEAREA,
                'itemid' => $designid,
                'filepath' => '/',
                'filename' => $filename,
            ], $content);
            $stored[$key] = $filename;
        }

        $sprites = [];
        foreach ((array)($manifest['sprites'] ?? []) as $key => $meta) {
            if (!isset($stored[(string)$key])) {
                continue;
            }
            $meta = (array)$meta;
            $sprites[(string)$key] = [
                'frames' => max(1, (int)$meta['frames']),
                'framewidth' => max(1, (int)$meta['framewidth']),
                'frameheight' => max(1, (int)$meta['frameheight']),
                'frameduration' => max(1, (int)$meta['frameduration']),
            ];
        }
        return ['source' => 'upload', 'assetslots' => $stored, 'sprites' => $sprites];
    }

    /**
     * Drop the copies store() kept of the replaced artwork, once the replacement has committed.
     *
     * @param int $designid The design.
     */
    public static function discard_previous(int $designid): void {
        get_file_storage()->delete_area_files(
            \context_system::instance()->id,
            'local_stackmathgame',
            self::FILEAREA_PREVIOUS,
            $designid
        );
    }

    /**
     * The stored files of an uploaded design, for export.
     *
     * @param \stdClass $design The design record.
     * @return array Key => [filename, content].
     */
    public static function stored_files(\stdClass $design): array {
        $record = json_decode((string)($design->assetmanifestjson ?? '{}'), true) ?: [];
        $fs = get_file_storage();
        $context = \context_system::instance();
        $files = [];
        foreach ((array)($record['assetslots'] ?? []) as $key => $filename) {
            $file = $fs->get_file($context->id, 'local_stackmathgame', self::FILEAREA, (int)$design->id, '/', (string)$filename);
            if ($file) {
                $files[(string)$key] = [(string)$filename, $file->get_content()];
            }
        }
        return $files;
    }

    /**
     * Resolve an uploaded design's artwork to URLs.
     *
     * @param \stdClass $design The design record.
     * @return array Map of asset key to URL.
     */
    public static function runtime_assets(\stdClass $design): array {
        $record = json_decode((string)($design->assetmanifestjson ?? '{}'), true) ?: [];
        $urls = [];
        foreach ((array)($record['assetslots'] ?? []) as $key => $filename) {
            $urls[(string)$key] = \moodle_url::make_pluginfile_url(
                \context_system::instance()->id,
                'local_stackmathgame',
                self::FILEAREA,
                (int)$design->id,
                '/',
                (string)$filename
            )->out(false);
        }
        return $urls;
    }

    /**
     * Return an uploaded design's sprite geometry.
     *
     * @param \stdClass $design The design record.
     * @return array Map of asset key to geometry.
     */
    public static function sprite_meta(\stdClass $design): array {
        $record = json_decode((string)($design->assetmanifestjson ?? '{}'), true) ?: [];
        return (array)($record['sprites'] ?? []);
    }

    /**
     * The design file a request asks for, when the current user may have it.
     *
     * Not for guests, only from the design area of the site, and only of a design games can use: one
     * that is switched off is shown to the people who work in the Studio alone.
     *
     * @param \context $context The context of the request.
     * @param string $filearea The file area.
     * @param string[] $args Item id, then the file path and name.
     * @return \stored_file|null The file, null when it is not served.
     */
    public static function served_file(\context $context, string $filearea, array $args): ?\stored_file {
        if ($filearea !== self::FILEAREA || $context->contextlevel !== CONTEXT_SYSTEM || !isloggedin() || isguestuser()) {
            return null;
        }
        $itemid = (int)array_shift($args);
        if (
            !\local_stackmathgame\game\theme_manager::get_theme($itemid)
            && !has_capability('local/stackmathgame:viewstudio', $context)
        ) {
            return null;
        }
        $filename = (string)array_pop($args);
        $filepath = $args ? '/' . implode('/', $args) . '/' : '/';
        $file = get_file_storage()->get_file($context->id, 'local_stackmathgame', $filearea, $itemid, $filepath, $filename);
        return $file && !$file->is_directory() ? $file : null;
    }
}

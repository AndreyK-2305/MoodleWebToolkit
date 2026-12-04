<?php
declare(strict_types=1);
defined('MOODLE_INTERNAL') || die();

/** Preserve obsolete visual blocks outside the restore tree. MBZs stay intact.
 *
 * Completion Progress is active independently; its completion semantics are not
 * asserted equivalent to the legacy block's configurable event tracking.
 */
function p6_preserve_legacy_progress_blocks(string $directory, string $reviewRoot): array {
    $ancestor = $reviewRoot;
    while ($ancestor !== dirname($ancestor)) {
        if (is_link($ancestor)) { throw new RuntimeException('LEGACY_BLOCK_REVIEW_UNSAFE_DESTINATION'); }
        $ancestor = dirname($ancestor);
    }
    $paths = array_merge(
        glob($directory . '/course/blocks/*/block.xml') ?: [],
        glob($directory . '/activities/*/blocks/*/block.xml') ?: []
    );
    sort($paths, SORT_STRING);
    $evidence = [];
    foreach ($paths as $path) {
        $dom = new DOMDocument();
        if (is_link($path) || !$dom->load($path, LIBXML_NONET)) {
            throw new RuntimeException('LEGACY_BLOCK_REVIEW_INVALID_XML');
        }
        $root = $dom->documentElement;
        $names = $root?->getElementsByTagName('blockname');
        if ($names === null || $names->length !== 1 || trim($names->item(0)->textContent) !== 'progress') {
            continue;
        }
        $folder = dirname($path);
        $id = $root->getAttribute('id');
        if ($root->tagName !== 'block' || !preg_match('/^[1-9][0-9]*$/', $id) ||
                basename($folder) !== 'progress_' . $id ||
                $root->getAttribute('version') !== '2016081800') {
            throw new RuntimeException('LEGACY_BLOCK_REVIEW_UNSUPPORTED_VERSION_OR_LAYOUT');
        }
        $relative = substr($folder, strlen(rtrim($directory, '/')) + 1);
        $destination = $reviewRoot . '/' . $relative;
        $ancestor = $destination;
        while (strlen($ancestor) >= strlen($reviewRoot)) {
            if (is_link($ancestor)) { throw new RuntimeException('LEGACY_BLOCK_REVIEW_UNSAFE_DESTINATION'); }
            $ancestor = dirname($ancestor);
        }
        if (!is_dir($destination) && !mkdir($destination, 0770, true) && !is_dir($destination)) {
            throw new RuntimeException('LEGACY_BLOCK_REVIEW_WRITE_FAILED');
        }
        $hashes = [];
        $bytes = 0;
        $files = [];
        foreach (new DirectoryIterator($folder) as $file) {
            if ($file->isDot()) { continue; }
            if ($file->isLink() || !$file->isFile() || !preg_match('/^[a-z_]+\.xml$/', $file->getFilename())) {
                throw new RuntimeException('LEGACY_BLOCK_REVIEW_UNSAFE_ENTRY');
            }
            $bytes += $file->getSize();
            if ($bytes > 16 * 1024 * 1024) { throw new RuntimeException('LEGACY_BLOCK_REVIEW_SIZE_LIMIT'); }
            $files[] = $file->getPathname();
            $name = $file->getFilename();
            $hash = hash_file('sha256', $file->getPathname());
            $copy = $destination . '/' . $name;
            if (is_link($copy) || (is_file($copy) && hash_file('sha256', $copy) !== $hash)) {
                throw new RuntimeException('LEGACY_BLOCK_REVIEW_EXISTING_EVIDENCE_CHANGED');
            }
            if (!is_file($copy) && !copy($file->getPathname(), $copy)) {
                throw new RuntimeException('LEGACY_BLOCK_REVIEW_COPY_FAILED');
            }
            if (hash_file('sha256', $copy) !== $hash) { throw new RuntimeException('LEGACY_BLOCK_REVIEW_HASH_MISMATCH'); }
            chmod($copy, 0640);
            $hashes[$name] = $hash;
        }
        ksort($hashes, SORT_STRING);
        $row = ['component'=>'block_progress', 'source_block_id'=>(int)$id,
            'relative_path'=>$relative, 'files_sha256'=>$hashes, 'bytes'=>$bytes,
            'action'=>'preserved_for_manual_review', 'manual_review_required'=>true,
            'active_component'=>'block_completion_progress',
            'automatic_configuration_conversion'=>false, 'academic_data_changed'=>false];
        $manifest = $destination . '/review.json';
        $json = json_encode($row, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($manifest . '.partial', $json, LOCK_EX) === false ||
                !rename($manifest . '.partial', $manifest)) {
            throw new RuntimeException('LEGACY_BLOCK_REVIEW_MANIFEST_FAILED');
        }
        // Only the disposable extraction is changed, after every original file
        // has a verified persistent copy in moodledata (included in final backup).
        foreach ($files as $file) {
            if (!unlink($file)) { throw new RuntimeException('LEGACY_BLOCK_REVIEW_EXTRACTION_FAILED'); }
        }
        if (!rmdir($folder)) { throw new RuntimeException('LEGACY_BLOCK_REVIEW_EXTRACTION_FAILED'); }
        $evidence[] = $row;
    }
    return $evidence;
}

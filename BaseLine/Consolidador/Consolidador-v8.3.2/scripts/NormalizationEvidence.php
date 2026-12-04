<?php
declare(strict_types=1);
defined('MOODLE_INTERNAL') || die();

function p6_verify_private_evidence_file(string $file,string $sha,int $bytes,string $subdirectory): void {
    global $CFG;
    $data = !empty($CFG->dataroot) ? realpath($CFG->dataroot) : false;
    $root = $data !== false ? realpath($data . '/' . $subdirectory) : false;
    $actual = realpath($file);
    if ($data === false || $root === false || !str_starts_with($root,$data . DIRECTORY_SEPARATOR) ||
            is_link($data . '/' . $subdirectory) || $actual === false || !str_starts_with($actual,$root . DIRECTORY_SEPARATOR) ||
            is_link($file) || !is_file($actual) || !preg_match('/^[a-f0-9]{64}$/',$sha) ||
            $bytes < 0 || filesize($actual) !== $bytes || hash_file('sha256',$actual) !== $sha) {
        throw new RuntimeException('NORMALIZATION_PRIVATE_EVIDENCE_INTEGRITY_FAILED');
    }
}

/** Check retained identifiers and legacy configurations before reuse/closure. */
function p6_verify_normalization_evidence(array $audit): void {
    global $CFG;
    $identifiers = $audit['legacy_random_identifier_evidence'] ?? null;
    if ($identifiers !== null) {
        if (!is_array($identifiers) ||
                ($identifiers['source_questions_sha256'] ?? '') !== ($audit['questions_xml_sha256_before'] ?? null) ||
                (int)($identifiers['counts']['questions'] ?? -1) !== (int)($audit['legacy_random_removed'] ?? -2) ||
                (int)($identifiers['counts']['entries'] ?? -1) !== (int)($audit['legacy_random_entries_removed'] ?? -2) ||
                (int)($identifiers['counts']['stamps'] ?? -1) !== (int)($audit['legacy_random_logical_stamps'] ?? -2)) {
            throw new RuntimeException('NORMALIZATION_IDENTIFIER_EVIDENCE_NOT_BOUND');
        }
        p6_verify_private_evidence_file((string)($identifiers['file'] ?? ''),(string)($identifiers['sha256'] ?? ''),
            (int)($identifiers['bytes'] ?? -1),'mwt-normalization-audits');
    }
    $aliases = $audit['local_alias_materialization']['materialization_evidence'] ?? null;
    if ($aliases !== null) {
        if (!is_array($aliases) || (int)($aliases['records'] ?? -1) !==
                (int)($audit['local_alias_materialization']['materialized_count'] ?? -2)) {
            throw new RuntimeException('NORMALIZATION_ALIAS_EVIDENCE_NOT_BOUND');
        }
        p6_verify_private_evidence_file((string)($aliases['file'] ?? ''),(string)($aliases['sha256'] ?? ''),
            (int)($aliases['bytes'] ?? -1),'mwt-file-alias-audits');
    }
    foreach ($audit['legacy_blocks_pending_manual_review'] ?? [] as $block) {
        $source = (string)($audit['source'] ?? '');
        $course = (string)($audit['course_key'] ?? '');
        $relative = (string)($block['relative_path'] ?? '');
        if (!preg_match('/^[a-z][a-z0-9_-]*$/',$source) || !preg_match('/^COURSE-[A-Z0-9_-]+-[A-F0-9]{12}$/',$course) ||
                !preg_match('~^(?:course|activities/[a-z][a-z0-9_]*_[1-9][0-9]*)/blocks/progress_[1-9][0-9]*$~',$relative)) {
            throw new RuntimeException('NORMALIZATION_LEGACY_BLOCK_EVIDENCE_NOT_BOUND');
        }
        foreach ($block['files_sha256'] ?? [] as $name=>$sha) {
            if (!preg_match('/^[a-z_]+\.xml$/',$name)) { throw new RuntimeException('NORMALIZATION_LEGACY_BLOCK_EVIDENCE_UNSAFE'); }
            $file = $CFG->dataroot . '/mwt-manual-review/' . $source . '/' . $course . '/' . $relative . '/' . $name;
            p6_verify_private_evidence_file($file,(string)$sha,is_file($file) ? filesize($file) : -1,'mwt-manual-review');
        }
    }
}

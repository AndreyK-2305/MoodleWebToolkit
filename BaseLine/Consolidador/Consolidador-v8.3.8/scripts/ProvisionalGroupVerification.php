<?php
declare(strict_types=1);

/** Prove recovery of the referenced group submissions and available attachments. */
function p6_verify_provisional_group_records($db, int $courseid, array $plan, array $inventory, string $filespath,
        ?string $payloadroot = null): array {
    $items = array_values(array_filter($plan['items'] ?? [], static fn(array $item): bool =>
        ($item['type'] ?? '') === 'missing_source_group'));
    if (!$items) { return ['groups' => [], 'submission_rows_verified' => 0, 'files_verified' => 0, 'members_created' => 0]; }
    $identity = p5_prepare_module_identities(p6_project_missing_source_modules($inventory,$plan['items']??[]), (string)$plan['source'], (int)$plan['source_course_id']);
    $groups = []; $submissions = []; $contexts = []; $modules = [];
    foreach ($items as $item) {
        $matches = $db->get_records('groups', ['courseid' => $courseid, 'idnumber' => $item['provisional_idnumber']]);
        if (count($matches) !== 1) { throw new RuntimeException('PROVISIONAL_GROUP_NOT_RESTORED'); }
        $group = reset($matches);
        if ((string)$group->name !== $item['provisional_name'] || $db->record_exists('groups_members', ['groupid' => $group->id])) {
            throw new RuntimeException('PROVISIONAL_GROUP_MEMBERSHIP_OR_IDENTITY_CHANGED');
        }
        $groups[] = ['source_group_id' => $item['group_id'], 'target_group_id' => (int)$group->id,
            'name' => $group->name, 'members_created' => 0, 'manual_review_required' => true];
        foreach ($item['submissions'] as $source) {
            $moduleid = (int)$source['source_module_id'];
            if (!isset($modules[$moduleid])) {
                $marker = $identity['modules_by_source_id'][$moduleid]['effective_idnumber'] ?? null;
                if ($marker === null) { throw new RuntimeException('PROVISIONAL_GROUP_MODULE_MAPPING_MISSING'); }
                $found = $db->get_records_sql('SELECT cm.id,cm.instance FROM {course_modules} cm JOIN {modules} m ON m.id=cm.module WHERE cm.course=:course AND cm.idnumber=:marker AND m.name=:modname',
                    ['course' => $courseid, 'marker' => $marker, 'modname' => 'assign']);
                if (count($found) !== 1) { throw new RuntimeException('PROVISIONAL_GROUP_MODULE_MAPPING_AMBIGUOUS'); }
                $modules[$moduleid] = reset($found);
            }
            $module = $modules[$moduleid];
            $records = $db->get_records('assign_submission', ['assignment' => $module->instance, 'userid' => 0,
                'groupid' => $group->id, 'attemptnumber' => (int)$source['attempt_number']]);
            if (count($records) !== 1 || (string)reset($records)->status !== $source['status']) {
                throw new RuntimeException('PROVISIONAL_GROUP_SUBMISSION_NOT_RESTORED source_submission_id=' . $source['submission_id']);
            }
            $oldid = (int)$source['submission_id'];
            if (isset($submissions[$oldid])) { throw new RuntimeException('PROVISIONAL_GROUP_SUBMISSION_MAPPING_AMBIGUOUS'); }
            $submissions[$oldid] = (int)reset($records)->id;
            $contexts[$oldid] = context_module::instance((int)$module->id)->id;
        }
    }
    if (!is_readable($filespath) || hash_file('sha256', $filespath) !== ($plan['source_files_xml_sha256'] ?? null)) {
        throw new RuntimeException('PROVISIONAL_GROUP_FILE_EVIDENCE_CHANGED');
    }
    $omitted = array_fill_keys(p6_degradation_approved_file_ids($plan), true);
    $verified = 0; $recovered = 0; $approvedmissing = 0; $external = 0; $storage = get_file_storage();
    foreach (mwt_backup_file_records($filespath) as $node) {
        $component = (string)p5_dom_direct_text($node, 'component');
        $oldid = (int)p5_dom_direct_text($node, 'itemid');
        $filename = (string)p5_dom_direct_text($node, 'filename');
        if (!str_starts_with($component, 'assignsubmission_') || !isset($submissions[$oldid]) || $filename === '.') { continue; }
        if (isset($omitted[(int)$node->getAttribute('id')])) { $approvedmissing++; continue; }
        $repository = p5_dom_direct_text($node, 'repositorytype');
        if (!p6_backup_nullish($repository) && $repository !== 'local') { $external++; continue; }
        $file = $storage->get_file($contexts[$oldid], $component, (string)p5_dom_direct_text($node, 'filearea'),
            $submissions[$oldid], (string)p5_dom_direct_text($node, 'filepath'), $filename);
        if (!$file && $payloadroot !== null) {
            $file = p6_preserve_provisional_group_attachment($storage, $node, $contexts[$oldid],
                $submissions[$oldid], $payloadroot);
            $recovered++;
        }
        if (!$file || $file->get_contenthash() !== p5_dom_direct_text($node, 'contenthash') ||
                $file->get_filesize() !== (int)p5_dom_direct_text($node, 'filesize')) {
            throw new RuntimeException('PROVISIONAL_GROUP_ATTACHMENT_NOT_RESTORED file_id=' . $node->getAttribute('id'));
        }
        $handle = $file->get_content_file_handle();
        if (!is_resource($handle)) { throw new RuntimeException('PROVISIONAL_GROUP_ATTACHMENT_UNREADABLE'); }
        fclose($handle); $verified++;
    }
    return ['groups' => $groups, 'submission_rows_verified' => count($submissions), 'files_verified' => $verified,
        'files_recovered_from_original_payload' => $recovered,
        'approved_missing_files' => $approvedmissing, 'external_references_pending_review' => $external,
        'file_verification' => 'contenthash_and_size_metadata_match_and_payload_readable', 'members_created' => 0];
}

/** Preserve available bytes Moodle skipped for a group draft, using the proved submission mapping. */
function p6_preserve_provisional_group_attachment($storage, DOMElement $node, int $contextid,
        int $submissionid, string $payloadroot) {
    $hash = (string)p5_dom_direct_text($node, 'contenthash');
    $size = (string)p5_dom_direct_text($node, 'filesize');
    if (!preg_match('/^[a-f0-9]{40}$/D', $hash) || !preg_match('/^[0-9]+$/D', $size)) {
        throw new RuntimeException('PROVISIONAL_GROUP_ATTACHMENT_SOURCE_INVALID');
    }
    $root = realpath($payloadroot);
    $path = $payloadroot.'/files/'.substr($hash, 0, 2).'/'.$hash;
    $real = realpath($path);
    if ($root === false || $real === false || !str_starts_with($real, $root.DIRECTORY_SEPARATOR) ||
            is_link($path) || !is_file($real) || filesize($real) !== (int)$size || sha1_file($real) !== $hash) {
        throw new RuntimeException('PROVISIONAL_GROUP_ATTACHMENT_SOURCE_PAYLOAD_INVALID file_id='.$node->getAttribute('id'));
    }
    $record = [
        'contextid' => $contextid, 'component' => (string)p5_dom_direct_text($node, 'component'),
        'filearea' => (string)p5_dom_direct_text($node, 'filearea'), 'itemid' => $submissionid,
        'filepath' => (string)p5_dom_direct_text($node, 'filepath'),
        'filename' => (string)p5_dom_direct_text($node, 'filename'),
        // Group submissions have no individual owner; do not invent a member or assign another user's ID.
        'userid' => 0,
    ];
    if (!str_starts_with($record['component'], 'assignsubmission_') || $contextid < 1 || $submissionid < 1 ||
            $record['filename'] === '' || $record['filename'] === '.' ||
            str_contains($record['filename'], '/') || str_contains($record['filename'], '\\') ||
            !str_starts_with($record['filepath'], '/') || !str_ends_with($record['filepath'], '/') ||
            in_array('..', explode('/', $record['filepath']), true)) {
        throw new RuntimeException('PROVISIONAL_GROUP_ATTACHMENT_TARGET_INVALID');
    }
    foreach (['author', 'license', 'mimetype'] as $field) {
        $value = p5_dom_direct_text($node, $field);
        if (!p6_backup_nullish($value)) {$record[$field] = $value;}
    }
    foreach (['timecreated', 'timemodified'] as $field) {
        $value = p5_dom_direct_text($node, $field);
        if (preg_match('/^[0-9]+$/D', (string)$value)) {$record[$field] = (int)$value;}
    }
    $file = $storage->create_file_from_pathname($record, $real);
    if (!$file || $file->get_contenthash() !== $hash || $file->get_filesize() !== (int)$size) {
        throw new RuntimeException('PROVISIONAL_GROUP_ATTACHMENT_PRESERVATION_FAILED');
    }
    return $file;
}

/** Bind the recovery receipt to its immutable applied checkpoint during reuse and sealing. */
function p6_verify_group_recovery_receipt(string $phase6, array $checkpoint): void {
    global $DB;
    p6_verify_applied_group_repair($phase6,$checkpoint);
    $sha = $checkpoint['provisional_group_verification_sha256'] ?? null;
    if ($sha === null) { return; }
    $path = rtrim($phase6, '/\\') . '/group-recovery-verifications/verification-' . p6_backup_basename($checkpoint['course_key']) . '.json';
    if (!preg_match('/^[a-f0-9]{64}$/D', $sha) || is_link($path) || !is_readable($path) || hash_file('sha256', $path) !== $sha) {
        throw new RuntimeException('PROVISIONAL_GROUP_VERIFICATION_SEAL_INVALID');
    }
    $document = p5_read_json($path);
    foreach (['course_key', 'source_backup_sha256', 'degradation_plan_sha256'] as $field) {
        if (($document[$field] ?? null) !== ($checkpoint[$field] ?? null)) { throw new RuntimeException('PROVISIONAL_GROUP_VERIFICATION_BINDING_INVALID'); }
    }
    $groups = $document['verification']['groups'] ?? null;
    if (!is_array($groups) || !$groups) { throw new RuntimeException('PROVISIONAL_GROUP_VERIFICATION_BINDING_INVALID'); }
    foreach ($groups as $group) {
        $current = $DB->get_record('groups', ['id' => (int)$group['target_group_id'], 'courseid' => (int)$checkpoint['target_course_id']]);
        $marker = 'MWT-GRP-' . substr(hash('sha256', $checkpoint['course_key'] . ':' . (int)$group['source_group_id']), 0, 32);
        if (!$current || $current->name !== $group['name'] || $current->idnumber !== $marker ||
                $DB->record_exists('groups_members', ['groupid' => $current->id])) {
            throw new RuntimeException('PROVISIONAL_GROUP_CHANGED_AFTER_VERIFICATION');
        }
    }
}

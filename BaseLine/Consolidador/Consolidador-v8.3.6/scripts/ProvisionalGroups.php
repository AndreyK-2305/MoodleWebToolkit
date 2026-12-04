<?php
declare(strict_types=1);

/** Recover group references without inventing memberships or altering original archives. */
function p6_provisional_group_items(string $directory, string $coursekey, string $source, int $courseid): array {
    $groupfile = $directory . '/groups.xml';
    if (!is_readable($groupfile)) { return []; }
    $dom = new DOMDocument();
    if (!$dom->load($groupfile, LIBXML_NONET | LIBXML_PARSEHUGE) || $dom->documentElement->tagName !== 'groups') {
        throw new RuntimeException('GROUP_RECOVERY_METADATA_INVALID');
    }
    $known = [];
    foreach ((new DOMXPath($dom))->query('/groups/group[@id]') as $group) { $known[(int)$group->getAttribute('id')] = true; }
    $missing = [];
    foreach (glob($directory . '/activities/assign_*') ?: [] as $activity) {
        $module = new DOMDocument();
        if (!$module->load($activity . '/module.xml', LIBXML_NONET)) { throw new RuntimeException('GROUP_RECOVERY_MODULE_INVALID'); }
        $moduleid = (int)$module->documentElement->getAttribute('id');
        if ($moduleid < 1) { throw new RuntimeException('GROUP_RECOVERY_MODULE_INVALID'); }
        foreach (p5_backup_xml_documents($activity) as $xml) {
            foreach ((new DOMXPath($xml))->query('//*[local-name()="submission"]') as $node) {
                $groupid = p5_dom_direct_text($node, 'groupid');
                if ($groupid === null || $groupid === '0') { continue; }
                if (!preg_match('/^[1-9][0-9]*$/D', $groupid)) { throw new RuntimeException('GROUP_RECOVERY_REFERENCE_INVALID'); }
                $id = (int)$groupid;
                if (isset($known[$id])) { continue; }
                $user = p5_dom_direct_text($node, 'userid');
                $status = p5_dom_direct_text($node, 'status');
                $attempt = p5_dom_direct_text($node, 'attemptnumber');
                $submissionid = (int)$node->getAttribute('id');
                if ($user !== '0' || $status === null || $attempt === null || !preg_match('/^[0-9]+$/D', $attempt) || $submissionid < 1) {
                    throw new RuntimeException('GROUP_RECOVERY_SUBMISSION_INVALID');
                }
                $missing[$id][] = ['source_module_id' => $moduleid, 'submission_id' => $submissionid,
                    'attempt_number' => (int)$attempt, 'status' => $status];
            }
        }
    }
    ksort($missing, SORT_NUMERIC); $items = [];
    $alias = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $source), 0, 3));
    foreach ($missing as $id => $submissions) {
        $items[] = ['course_key' => $coursekey, 'source' => $source, 'source_course_id' => $courseid,
            'type' => 'missing_source_group', 'classification' => 'provisional_group_pending_manual_review',
            'group_id' => $id, 'provisional_name' => 'Grupo pendiente ' . $alias . '-' . $courseid . '-' . $id,
            'provisional_idnumber' => 'MWT-GRP-' . substr(hash('sha256', $coursekey . ':' . $id), 0, 32),
            'submission_rows' => count($submissions), 'submissions' => $submissions,
            'members_known' => false, 'members_created' => 0,
            'file_id' => null, 'component' => '', 'filearea' => '', 'filename' => '', 'contenthash' => '',
            'relation' => 'groups', 'reason' => 'El respaldo contiene entregas de un grupo cuyos datos e integrantes están ausentes. Se conserva con un grupo provisional sin miembros para revisión manual.',
            'action' => 'create_provisional_group_with_warning', 'blocking' => false];
    }
    return $items;
}

/** Only groups.xml and the course inforef of the derived extraction can change. */
function p6_apply_provisional_groups(string $directory, array $plan): array {
    $items = array_values(array_filter($plan['items'] ?? [], static fn(array $item): bool =>
        ($item['type'] ?? '') === 'missing_source_group' && ($item['action'] ?? '') === 'create_provisional_group_with_warning' &&
        ($item['blocking'] ?? true) === false));
    if (!$items) { return ['created_groups' => 0, 'groups' => [], 'members_created' => 0]; }
    $paths = ['groups' => $directory . '/groups.xml', 'references' => $directory . '/course/inforef.xml'];
    $documents = []; $before = [];
    foreach ($paths as $key => $path) {
        if (is_link($path) || !is_readable($path)) { throw new RuntimeException('GROUP_RECOVERY_INPUT_UNAVAILABLE'); }
        $before[$key] = hash_file('sha256', $path); $doc = new DOMDocument();
        if (!$doc->load($path, LIBXML_NONET | LIBXML_PARSEHUGE)) { throw new RuntimeException('GROUP_RECOVERY_INPUT_INVALID'); }
        $documents[$key] = $doc;
    }
    $groups = $documents['groups']; $references = $documents['references'];
    if ($groups->documentElement->tagName !== 'groups' || $references->documentElement->tagName !== 'inforef') {
        throw new RuntimeException('GROUP_RECOVERY_INPUT_INVALID');
    }
    $existing = [];
    foreach ((new DOMXPath($groups))->query('/groups/group[@id]') as $group) { $existing[(int)$group->getAttribute('id')] = true; }
    $refsection = (new DOMXPath($references))->query('/inforef/groupref')->item(0);
    if ($refsection === null) { $refsection = $references->documentElement->appendChild($references->createElement('groupref')); }
    $existingrefs = [];
    foreach ((new DOMXPath($references))->query('/inforef/groupref/group/id') as $node) { $existingrefs[(int)$node->textContent] = true; }
    $created = [];
    foreach ($items as $item) {
        $id = (int)$item['group_id'];
        if ($id < 1 || isset($existing[$id]) || ($item['members_created'] ?? -1) !== 0 || ($item['members_known'] ?? true) !== false) {
            throw new RuntimeException('GROUP_RECOVERY_PLAN_CONFLICT');
        }
        foreach ((new DOMXPath($groups))->query('/groups/group') as $original) {
            if (p5_dom_direct_text($original, 'name') === $item['provisional_name'] ||
                    p5_dom_direct_text($original, 'idnumber') === $item['provisional_idnumber']) {
                throw new RuntimeException('GROUP_RECOVERY_IDENTITY_CONFLICT');
            }
        }
        $group = $groups->createElement('group'); $group->setAttribute('id', (string)$id);
        foreach (['name' => $item['provisional_name'], 'idnumber' => $item['provisional_idnumber'],
            'description' => 'Grupo provisional recuperado durante la consolidación. Faltan los datos originales del grupo y sus integrantes; requiere revisión manual.',
            'descriptionformat' => '1', 'enrolmentkey' => '$@NULL@$', 'picture' => '0', 'visibility' => '0',
            'participation' => '1', 'timecreated' => '0', 'timemodified' => '0'] as $field => $value) {
            $node = $groups->createElement($field); $node->appendChild($groups->createTextNode((string)$value)); $group->appendChild($node);
        }
        $group->appendChild($groups->createElement('group_members')); $groups->documentElement->appendChild($group);
        if (!isset($existingrefs[$id])) {
            $ref = $references->createElement('group'); $ref->appendChild($references->createElement('id', (string)$id)); $refsection->appendChild($ref);
            $existingrefs[$id] = true;
        }
        $created[] = ['source_group_id' => $id, 'name' => $item['provisional_name'], 'idnumber' => $item['provisional_idnumber'],
            'submission_rows' => $item['submission_rows'], 'members_created' => 0, 'manual_review_required' => true];
        $existing[$id] = true;
    }
    $after = [];
    foreach ($paths as $key => $path) {
        $temporary = $path . '.partial-' . bin2hex(random_bytes(6));
        $mode = fileperms($path);
        if ($documents[$key]->save($temporary) === false || !chmod($temporary, $mode & 0777) || !rename($temporary, $path)) {
            throw new RuntimeException('GROUP_RECOVERY_WRITE_FAILED');
        }
        $after[$key] = hash_file('sha256', $path);
    }
    return ['created_groups' => count($created), 'groups' => $created, 'members_created' => 0,
        'metadata_sha256_before' => $before, 'metadata_sha256_after' => $after, 'original_backup_modified' => false];
}

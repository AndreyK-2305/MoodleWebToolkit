<?php
// Contrato de degradaciones detectables antes de iniciar el restore masivo.

declare(strict_types=1);

defined('MOODLE_INTERNAL') || die();
require_once __DIR__ . '/BackupFileXml.php';
require_once __DIR__ . '/MissingPayloadPolicy.php';
require_once __DIR__ . '/ProvisionalGroups.php';
require_once __DIR__ . '/LocalAliasPresence.php';
require_once __DIR__ . '/MissingSourceModules.php';
require_once __DIR__ . '/CourseBadgeRestorePolicy.php';

const P6_DEGRADATION_ANALYZER_VERSION = '2.5';

function p6_degradation_normalize_text(string $value): string {
    return (string)preg_replace('/\s+/u', ' ', trim($value));
}

function p6_degradation_normalize_member(string $member): string {
    $member = p6_validate_archive_member($member);
    return (string)preg_replace('#^(?:\./)+#', '', str_replace('\\', '/', $member));
}

/** @return array{type:string,members:array<string,array{name:string,size:?int}>,listing_sha256:string} */
function p6_degradation_archive_index(string $backup): array {
    if (!is_readable($backup)) {
        throw new RuntimeException('DEGRADATION_ARCHIVE_UNREADABLE: ' . $backup);
    }
    $members = [];
    $zip = new ZipArchive();
    if ($zip->open($backup) === true) {
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                $name = $zip->getNameIndex($index);
                if (!is_array($stat) || !is_string($name)) {
                    throw new RuntimeException('DEGRADATION_ARCHIVE_ENTRY_INVALID');
                }
                $candidate = (string)preg_replace('#^(?:\./)+#', '', $name);
                if ($candidate === '' || str_ends_with($candidate, '/')) {
                    continue;
                }
                $normalized = p6_degradation_normalize_member($name);
                if (isset($members[$normalized])) {
                    throw new RuntimeException(
                        'DEGRADATION_ARCHIVE_DUPLICATE_MEMBER: ' . $normalized
                    );
                }
                $members[$normalized] = [
                    'name' => $name,
                    'size' => isset($stat['size']) ? (int)$stat['size'] : null,
                ];
            }
        } finally {
            $zip->close();
        }
        $type = 'zip';
    } else {
        $listing = p6_archive_command_output(
            p6_tar_list_command($backup),
            'listar el MBZ para el preflight de degradaciones'
        );
        foreach (preg_split('/\r?\n/', $listing) ?: [] as $name) {
            if ($name === '') {
                continue;
            }
            $candidate = (string)preg_replace('#^(?:\./)+#', '', $name);
            if ($candidate === '' || str_ends_with($candidate, '/')) {
                continue;
            }
            $normalized = p6_degradation_normalize_member($name);
            if (isset($members[$normalized])) {
                throw new RuntimeException(
                    'DEGRADATION_ARCHIVE_DUPLICATE_MEMBER: ' . $normalized
                );
            }
            $members[$normalized] = ['name' => $name, 'size' => null];
        }
        $type = 'tar';
    }
    ksort($members, SORT_STRING);
    return [
        'type' => $type,
        'members' => $members,
        'listing_sha256' => hash('sha256', json_encode(
            array_keys($members),
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        )),
    ];
}

/** Hash source metadata without materializing multi-gigabyte XML in PHP memory. */
function p6_degradation_hash_member(string $backup, array $index, string $normalized): string {
    $entry = $index['members'][$normalized] ?? null;
    if (!is_array($entry)) {throw new RuntimeException('DEGRADATION_MEMBER_MISSING: '.$normalized);}
    $hash = hash_init('sha256');
    if (($index['type'] ?? '') === 'zip') {
        $zip = new ZipArchive();
        if ($zip->open($backup) !== true) {throw new RuntimeException('DEGRADATION_ZIP_REOPEN_FAILED');}
        try {
            $stream = $zip->getStream((string)$entry['name']);
            if (!is_resource($stream)) {throw new RuntimeException('DEGRADATION_MEMBER_UNREADABLE: '.$normalized);}
            try {$bytes = hash_update_stream($hash, $stream);} finally {fclose($stream);}
            if ($bytes === false || (isset($entry['size']) && $bytes !== (int)$entry['size'])) {
                throw new RuntimeException('DEGRADATION_MEMBER_SIZE_CHANGED: '.$normalized);
            }
        } finally {$zip->close();}
    } else {
        $stderr = tmpfile();
        if (!is_resource($stderr)) {throw new RuntimeException('DEGRADATION_HASH_TEMP_UNAVAILABLE');}
        try {
            $process = proc_open(p6_tar_member_to_stdout_command($backup, (string)$entry['name']),
                [1 => ['pipe', 'w'], 2 => $stderr], $pipes);
            if (!is_resource($process)) {throw new RuntimeException('DEGRADATION_MEMBER_UNREADABLE: '.$normalized);}
            try {$bytes = hash_update_stream($hash, $pipes[1]);} finally {fclose($pipes[1]);}
            $exit = proc_close($process);
            if ($bytes === false || $exit !== 0) {throw new RuntimeException('DEGRADATION_MEMBER_UNREADABLE: '.$normalized);}
        } finally {fclose($stderr);}
    }
    return hash_final($hash);
}

function p6_degradation_read_member(
    string $backup,
    array $index,
    string $normalized
): string {
    $entry = $index['members'][$normalized] ?? null;
    if (!is_array($entry)) {
        throw new RuntimeException('DEGRADATION_MEMBER_MISSING: ' . $normalized);
    }
    if (($index['type'] ?? '') === 'zip') {
        $zip = new ZipArchive();
        if ($zip->open($backup) !== true) {
            throw new RuntimeException('DEGRADATION_ZIP_REOPEN_FAILED');
        }
        try {
            $contents = $zip->getFromName((string)$entry['name']);
            if (!is_string($contents)) {
                throw new RuntimeException('DEGRADATION_MEMBER_UNREADABLE: ' . $normalized);
            }
            return $contents;
        } finally {
            $zip->close();
        }
    }
    return p6_archive_command_output(
        p6_tar_member_to_stdout_command($backup, (string)$entry['name']),
        'leer ' . $normalized . ' del MBZ'
    );
}

function p6_degradation_remove_tree(string $directory): void {
    if (!is_dir($directory)) {
        return;
    }
    foreach (new FilesystemIterator($directory) as $item) {
        $path = $item->getPathname();
        if ($item->isDir() && !$item->isLink()) {
            p6_degradation_remove_tree($path);
            continue;
        }
        if (!unlink($path)) {
            throw new RuntimeException('DEGRADATION_CACHE_CLEANUP_FAILED');
        }
    }
    if (!rmdir($directory)) {
        throw new RuntimeException('DEGRADATION_CACHE_CLEANUP_FAILED');
    }
}

/** Extrae únicamente XML; nunca copia payloads files/<contenthash>. */
function p6_degradation_extract_xml_metadata(
    string $backup,
    array $index,
    string $cache,
    string $backupsha
): array {
    $marker = rtrim($cache, '/\\') . '/.metadata-cache.json';
    if (is_readable($marker)) {
        $cached = json_decode((string)file_get_contents($marker), true);
        if (is_array($cached) &&
                ($cached['source_backup_sha256'] ?? '') === $backupsha &&
                ($cached['listing_sha256'] ?? '') === $index['listing_sha256'] &&
                ($cached['status'] ?? '') === 'complete') {
            return ['cache_hit' => true, 'xml_members' => (int)$cached['xml_members']];
        }
    }
    p6_degradation_remove_tree($cache);
    if (!mkdir($cache, 0770, true) && !is_dir($cache)) {
        throw new RuntimeException('DEGRADATION_CACHE_CREATE_FAILED');
    }
    $xmlmembers = [];
    foreach ($index['members'] as $normalized => $entry) {
        if (str_ends_with(strtolower($normalized), '.xml')) {
            $xmlmembers[$normalized] = (string)$entry['name'];
        }
    }
    if (!isset($xmlmembers['files.xml']) || !isset($xmlmembers['moodle_backup.xml'])) {
        throw new RuntimeException('DEGRADATION_ESSENTIAL_XML_MISSING');
    }
    if (($index['type'] ?? '') === 'zip') {
        $zip = new ZipArchive();
        if ($zip->open($backup) !== true) { throw new RuntimeException('DEGRADATION_ZIP_REOPEN_FAILED'); }
        try {
        foreach ($xmlmembers as $normalized => $member) {
            $destination = $cache . '/' . $normalized;
            $parent = dirname($destination);
            if (!is_dir($parent) && !mkdir($parent, 0770, true) && !is_dir($parent)) {
                throw new RuntimeException('DEGRADATION_CACHE_CREATE_FAILED');
            }
            $input = $zip->getStream($member);
            $output = fopen($destination, 'wb');
            if ($input === false || $output === false) { throw new RuntimeException('DEGRADATION_MEMBER_UNREADABLE: ' . $normalized); }
            try {
                $copied = stream_copy_to_stream($input,$output);
                $expected = $index['members'][$normalized]['size'];
                if ($copied === false || ($expected !== null && $copied !== $expected)) { throw new RuntimeException('DEGRADATION_CACHE_WRITE_FAILED'); }
            } finally { fclose($input); fclose($output); }
        }
        } finally { $zip->close(); }
    } else {
        foreach (array_chunk(array_values($xmlmembers), 750) as $members) {
            $command = array_merge([
                'tar', '--extract', '--file', $backup, '--directory', $cache,
                '--no-same-owner', '--no-same-permissions', '--',
            ], $members);
            p6_archive_command_output($command, 'extraer metadata XML selectiva del MBZ');
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($cache, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        ) as $item) {
            if ($item->isLink() || (!$item->isDir() && !$item->isFile())) {
                throw new RuntimeException('DEGRADATION_CACHE_UNSAFE_ENTRY');
            }
        }
    }
    $document = [
        'schema_version' => '1.0',
        'status' => 'complete',
        'source_backup_sha256' => $backupsha,
        'listing_sha256' => $index['listing_sha256'],
        'xml_members' => count($xmlmembers),
    ];
    p5_write_json($marker, $document);
    return ['cache_hit' => false, 'xml_members' => count($xmlmembers)];
}

function p6_degradation_resolution_map(array $rows): array {
    $result = [];
    foreach ($rows as $row) {
        $coursekey = strtoupper(trim((string)($row['course_key'] ?? '')));
        $type = strtolower(trim((string)($row['type'] ?? '')));
        $relation = strtolower(trim((string)($row['relation'] ?? '')));
        $identifier = strtolower(trim((string)($row['identifier'] ?? '')));
        $decision = strtolower(trim((string)($row['decision'] ?? '')));
        $operator = p6_degradation_normalize_text((string)($row['operator'] ?? ''));
        $evidence = p6_degradation_normalize_text((string)($row['evidence'] ?? ''));
        $reason = p6_degradation_normalize_text((string)($row['reason'] ?? ''));
        if ($coursekey === '' && $type === '' && $relation === '' &&
                $identifier === '' && $decision === '' && $operator === '' &&
                $evidence === '' && $reason === '') {
            continue;
        }
        $validstructural = $type === 'structural_mismatch' &&
            preg_match('/^[a-z][a-z0-9_]*$/', $relation) &&
            $identifier === '';
        $validmissing = $type === 'missing_payload' &&
            $relation === 'files' && preg_match('/^[1-9][0-9]*$/', $identifier) &&
            $operator !== '' && $evidence !== '';
        $validmodule = $type === 'missing_source_module' && $relation === 'modules' &&
            preg_match('/^[1-9][0-9]*$/D', $identifier) && $operator !== '' &&
            preg_match('/^backup_sha256=[a-f0-9]{64}$/D', $evidence);
        $validbadges = $type === 'course_badges' && $relation === 'badges' && $identifier === '' &&
            $operator !== '' && preg_match('/^backup_sha256=[a-f0-9]{64}$/D', $evidence) &&
            in_array($decision, ['preserve_badges','omit_badges'], true);
        $validquiz = $type === 'incomplete_quiz_attempts' && $relation === 'quiz_attempts' && $identifier === '' &&
            $operator !== '' && preg_match('/^backup_sha256=[a-f0-9]{64};attempts_sha256=[a-f0-9]{64}$/D', $evidence) &&
            $decision === 'omit_incomplete_quiz_attempts';
        if (!preg_match('/^COURSE-[A-Z0-9_-]+-[A-F0-9]{12}$/', $coursekey) ||
                (!$validbadges && !$validquiz && (!($validstructural || $validmissing || $validmodule) || $decision !== 'accept_warning')) ||
                $reason === '') {
            throw new RuntimeException('DEGRADATION_RESOLUTION_INVALID');
        }
        $canonical = [
            'course_key' => $coursekey,
            'type' => $type,
            'relation' => $relation,
            'identifier' => $identifier,
            'decision' => $decision,
            'operator' => $operator,
            'evidence' => $evidence,
            'reason' => $reason,
        ];
        $key = implode('|', [$coursekey, $type, $relation, $identifier]);
        if (isset($result[$key])) {
            throw new RuntimeException('DEGRADATION_RESOLUTION_DUPLICATE: ' . $key);
        }
        $result[$key] = $canonical;
    }
    ksort($result, SORT_STRING);
    return $result;
}

function p6_degradation_course_resolutions(array $resolutions, string $coursekey): array {
    $coursekey = strtoupper(trim($coursekey));
    $rows = array_values(array_filter(
        $resolutions,
        static fn(array $row): bool => ($row['course_key'] ?? '') === $coursekey
    ));
    usort($rows, static fn(array $a, array $b): int =>
        [$a['course_key'], $a['type'], $a['relation'], $a['identifier'],
            $a['decision'], $a['operator'], $a['evidence'], $a['reason']] <=>
        [$b['course_key'], $b['type'], $b['relation'], $b['identifier'],
            $b['decision'], $b['operator'], $b['evidence'], $b['reason']]
    );
    return $rows;
}

function p6_degradation_course_resolution_hash(
    array $resolutions,
    string $coursekey
): string {
    return p6_value_sha256(
        p6_degradation_course_resolutions($resolutions, $coursekey)
    );
}

function p6_degradation_find_resolution(
    array $resolutions,
    string $coursekey,
    string $type,
    string $relation,
    string $identifier = ''
): ?array {
    $key = implode('|', [
        strtoupper(trim($coursekey)),
        strtolower(trim($type)),
        strtolower(trim($relation)),
        strtolower(trim($identifier)),
    ]);
    return isset($resolutions[$key]) && is_array($resolutions[$key])
        ? $resolutions[$key] : null;
}

function p6_degradation_source_integrity_map(array $rows): array {
    $result = [];
    foreach ($rows as $row) {
        $sourceid = strtolower(trim((string)($row['source_id'] ?? '')));
        $policy = strtolower(trim((string)($row['integrity_policy'] ?? '')));
        $operator = p6_degradation_normalize_text((string)($row['operator'] ?? ''));
        $evidence = p6_degradation_normalize_text((string)($row['evidence'] ?? ''));
        $reason = p6_degradation_normalize_text((string)($row['reason'] ?? ''));
        if ($sourceid === '' && $policy === '' && $operator === '' &&
                $evidence === '' && $reason === '') {
            continue;
        }
        if (!preg_match('/^[a-z][a-z0-9_-]*$/', $sourceid) ||
                !in_array($policy, ['expected_complete', 'known_degraded', 'unknown'], true) ||
                $operator === '' || $evidence === '' || $reason === '' ||
                isset($result[$sourceid])) {
            throw new RuntimeException('SOURCE_INTEGRITY_POLICY_INVALID: ' . $sourceid);
        }
        $result[$sourceid] = [
            'source_id' => $sourceid,
            'integrity_policy' => $policy,
            'operator' => $operator,
            'evidence' => $evidence,
            'reason' => $reason,
        ];
    }
    ksort($result, SORT_STRING);
    return $result;
}

function p6_degradation_source_integrity_policy(
    array $policies,
    string $sourceid
): array {
    $sourceid = strtolower(trim($sourceid));
    return $policies[$sourceid] ?? [
        'source_id' => $sourceid,
        'integrity_policy' => 'unknown',
        'operator' => '',
        'evidence' => '',
        'reason' => 'No existe una política de integridad explícita para esta fuente.',
    ];
}

function p6_degradation_source_integrity_hash(array $policy): string {
    return p6_value_sha256($policy);
}

function p6_degradation_plan_reusable(array $plan, array $dependencies): bool {
    if (($plan['schema_version'] ?? '') !== '1.1' ||
            ($plan['analyzer_version'] ?? '') !== P6_DEGRADATION_ANALYZER_VERSION) {
        return false;
    }
    foreach ($dependencies as $field => $expected) {
        if (($plan[$field] ?? null) !== $expected) {
            return false;
        }
    }
    return true;
}

function p6_degradation_file_items(
    string $filesxml,
    array $members,
    string $coursekey,
    string $sourceid,
    array $sourceintegrity,
    array $resolutions = [],
    bool $fromPath = false
): array {
    $dom = null;
    if ($fromPath) {
        $records = mwt_backup_file_records($filesxml);
    } else {
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        if (!$dom->loadXML($filesxml, LIBXML_NONET)) { throw new RuntimeException('DEGRADATION_FILES_XML_INVALID'); }
        $records = (new DOMXPath($dom))->query('/files/file') ?: [];
    }
    $recordfactory = static function() use ($fromPath, $filesxml, $dom): iterable {
        return $fromPath ? mwt_backup_file_records($filesxml) : ((new DOMXPath($dom))->query('/files/file') ?: []);
    };
    $missingaliases = p6_local_alias_missing_payload_ids($recordfactory, $members);
    $items = [];
    foreach ($records as $node) {
        if (!$node instanceof DOMElement) {
            continue;
        }
        $filename = (string)(p5_dom_direct_text($node, 'filename') ?? '');
        if ($filename === '.') {
            continue;
        }
        $repositorytype = p5_dom_direct_text($node, 'repositorytype');
        $reference = p5_dom_direct_text($node, 'reference');
        $missingalias = isset($missingaliases[(int)$node->getAttribute('id')]);
        if ((!p6_backup_nullish($repositorytype) || !p6_backup_nullish($reference)) && !$missingalias) {
            continue;
        }
        $component = (string)(p5_dom_direct_text($node, 'component') ?? '');
        $filearea = (string)(p5_dom_direct_text($node, 'filearea') ?? '');
        if (p5_is_regenerable_editpdf_file([
            'component' => $component,
            'filearea' => $filearea,
            'filename' => $filename,
        ])) {
            continue;
        }
        $contenthash = strtolower((string)(p5_dom_direct_text($node, 'contenthash') ?? ''));
        if (!preg_match('/^[a-f0-9]{40}$/', $contenthash)) {
            throw new RuntimeException(
                'DEGRADATION_FILE_METADATA_INVALID file_id=' .
                (int)$node->getAttribute('id')
            );
        }
        $payload = 'files/' . substr($contenthash, 0, 2) . '/' . $contenthash;
        if (isset($members[$payload])) {
            continue;
        }
        $fileid = (int)$node->getAttribute('id');
        $resolution = p6_degradation_find_resolution(
            $resolutions,
            $coursekey,
            'missing_payload',
            'files',
            (string)$fileid
        );
        $known = ($sourceintegrity['integrity_policy'] ?? 'unknown') ===
            'known_degraded';
        $usericonwarning = $component === 'user' && $filearea === 'icon';
        $rule = p6_missing_payload_rule($usericonwarning, $known, $resolution);
        $items[] = [
            'course_key' => $coursekey,
            'source' => $sourceid,
            'type' => 'missing_payload',
            'source_integrity' => (string)($sourceintegrity['integrity_policy'] ?? 'unknown'),
            'classification' => $rule['classification'],
            'file_id' => $fileid,
            'component' => $component,
            'filearea' => $filearea,
            'filename' => $filename,
            'contenthash' => $contenthash,
            'relation' => 'files',
            'reason' => $missingalias ? 'El alias local no tiene contenido físico ni un destino disponible dentro del respaldo. '.$rule['reason'] : $rule['reason'],
            'action' => $rule['action'],
            'blocking' => $rule['blocking'],
            'resolution' => $resolution,
        ];
    }
    usort($items, static fn(array $a, array $b): int =>
        [$a['file_id'], $a['contenthash']] <=> [$b['file_id'], $b['contenthash']]
    );
    return $items;
}

function p6_degradation_structural_items(
    array $inventory,
    string $sourceid,
    int $sourcecourseid,
    string $coursekey,
    string $metadata,
    array $resolutions,
    ?string $backupsha = null
): array {
    $identity = p5_prepare_module_identities($inventory, $sourceid, $sourcecourseid);
    $contexts = null;
    $activities = p5_rewrite_backup_module_idnumbers(
        $metadata,
        $identity['modules_by_source_id'],
        $contexts
    );
    $fileevidence = null;
    $candidates = p5_backup_relation_candidates($metadata, $activities, $fileevidence);
    $items = [];
    if ($backupsha !== null) {
        $incomplete = p6_incomplete_quiz_attempt_ids($candidates['quiz_attempts']);
        if ($incomplete !== []) {
            $digest = p6_value_sha256($incomplete);
            $approval = $resolutions[$coursekey.'|incomplete_quiz_attempts|quiz_attempts|'] ?? null;
            $evidence = 'backup_sha256='.$backupsha.';attempts_sha256='.$digest;
            if ($approval !== null && ($approval['evidence']??'') !== $evidence) {
                throw new RuntimeException('QUIZ_ATTEMPT_OMISSION_EVIDENCE_CHANGED');
            }
            $items[] = [
                'type'=>'incomplete_quiz_attempts', 'course_key'=>$coursekey, 'source'=>$sourceid,
                'source_course_id'=>$sourcecourseid, 'source_backup_sha256'=>$backupsha,
                'attempt_count'=>count($incomplete), 'attempts_sha256'=>$digest,
                'reason'=>'Estos intentos carecen del bloque de preguntas requerido por Moodle.',
                'decision'=>$approval['decision']??null, 'blocking'=>$approval===null,
            ];
        }
    }
    foreach ([
        'activity_completions', 'assignment_submissions', 'assignment_grades',
        'forum_discussions', 'forum_posts',
    ] as $relation) {
        $rows = $identity['inventory']['relations'][$relation] ?? [];
        if (!is_array($rows)) {
            throw new RuntimeException('DEGRADATION_RELATION_SCHEMA_INVALID: ' . $relation);
        }
        $structural = $candidates[$relation] ?? [];
        $fields = p5_relation_semantic_fields($rows, $relation);
        $expected = p5_relation_multiset($rows, $fields, $relation);
        $actual = p5_relation_multiset($structural, $fields, $relation);
        $differences = p5_relation_multiset_difference($expected, $actual);
        if (!$differences) {
            continue;
        }
        $rowdifference = array_sum(array_map(
            static fn(array $row): int => abs((int)$row['difference']),
            $differences
        ));
        $items[] = [
            'course_key' => $coursekey,
            'source' => $sourceid,
            'type' => 'structural_mismatch',
            'event' => 'STRUCTURAL_OBSERVATION',
            'classification' => 'structural_observation',
            'file_id' => null,
            'component' => '',
            'filearea' => '',
            'filename' => '',
            'contenthash' => '',
            'relation' => $relation,
            'inventory_rows' => count($rows),
            'structural_rows' => count($structural),
            'row_difference' => $rowdifference,
            'differences' => array_slice($differences, 0, 100),
            'reason' => 'La representación entre versiones se valida mediante restore nativo y verificación posterior.',
            'action' => 'delegate_to_moodle_native_restore',
            'blocking' => false,
        ];
    }
    return $items;
}

function p6_build_course_degradation_plan(
    string $backup,
    string $backupsha,
    array $inventory,
    string $sourceid,
    int $sourcecourseid,
    string $coursekey,
    string $cache,
    array $resolutions = [],
    array $sourceintegrity = []
): array {
    $started = microtime(true);
    $index = p6_degradation_archive_index($backup);
    $cacheinfo = p6_degradation_extract_xml_metadata($backup,$index,$cache,$backupsha);
    $badgeitem = p6_course_badge_restore_item($cache,$coursekey,$sourceid,$sourcecourseid,$backupsha,$resolutions);
    $items = p6_degradation_file_items(
        $cache . '/files.xml',
        $index['members'],
        $coursekey,
        $sourceid,
        $sourceintegrity,
        $resolutions,
        true
    );
    if ($badgeitem !== null) {array_unshift($items, $badgeitem);}
    $items = array_merge($items, p6_provisional_group_items($cache, $coursekey, $sourceid, $sourcecourseid));
    $moduleitems=p6_missing_source_module_items($inventory,$cache,$coursekey,$sourceid,$sourcecourseid,$backupsha,$resolutions);
    $items=array_merge($items,$moduleitems);
    try {
        $items = array_merge($items, p6_degradation_structural_items(
            p6_project_missing_source_modules($inventory,$moduleitems),
            $sourceid,
            $sourcecourseid,
            $coursekey,
            $cache,
            $resolutions,
            $backupsha
        ));
    } catch (Throwable $error) {
        $items[] = [
            'course_key' => $coursekey,
            'source' => $sourceid,
            'type' => 'structural_analysis_error',
            'classification' => 'blocking',
            'relation' => '',
            'reason' => $error->getMessage(),
            'action' => 'block_before_restore',
            'blocking' => true,
        ];
    }
    $blocking = count(array_filter(
        $items,
        static fn(array $item): bool => ($item['blocking'] ?? true) === true
    ));
    $missing = count(array_filter(
        $items,
        static fn(array $item): bool => ($item['type'] ?? '') === 'missing_payload'
    ));
    $knownmissing = count(array_filter(
        $items,
        static fn(array $item): bool =>
            ($item['classification'] ?? '') === 'known_source_degradation'
    ));
    $unexpectedmissing = count(array_filter(
        $items,
        static fn(array $item): bool => in_array(
            $item['classification'] ?? '',
            ['unexpected_missing_payload', 'unexpected_missing_payload_approved', 'unexpected_missing_payload_warning'],
            true
        )
    ));
    $unexpectedapproved = count(array_filter(
        $items,
        static fn(array $item): bool =>
            ($item['classification'] ?? '') === 'unexpected_missing_payload_approved'
    ));
    $itemstoomit = count(array_filter(
        $items,
        static fn(array $item): bool =>
            ($item['type'] ?? '') === 'missing_payload' &&
            in_array($item['action'] ?? '', ['omit_known_missing', 'omit_missing_with_warning'], true) &&
            ($item['blocking'] ?? true) === false
    ));
    $structural = count(array_filter(
        $items,
        static fn(array $item): bool => ($item['type'] ?? '') === 'structural_mismatch'
    ));
    return [
        'schema_version' => '1.1',
        'phase' => '6-course-degradation-plan',
        'analyzer_version' => P6_DEGRADATION_ANALYZER_VERSION,
        'generated_at_utc' => gmdate('c'),
        'course_key' => $coursekey,
        'source' => $sourceid,
        'source_course_id' => $sourcecourseid,
        'source_backup_sha256' => $backupsha,
        'archive_type' => $index['type'],
        'archive_listing_sha256' => $index['listing_sha256'],
        'status' => $blocking > 0 ? 'blocking' : ($items ? 'warnings_detected' : 'clean'),
        'blocking_errors' => $blocking,
        'missing_payloads' => $missing,
        'source_files_xml_sha256' => hash_file('sha256', $cache . '/files.xml'),
        'known_degraded_missing_payloads' => $knownmissing,
        'unexpected_missing_payloads' => $unexpectedmissing,
        'unexpected_missing_payloads_approved' => $unexpectedapproved,
        'automatic_missing_payload_warnings' => count(array_filter($items, static fn(array $item): bool => ($item['classification'] ?? '') === 'unexpected_missing_payload_warning')),
        'structural_warnings' => $structural - count(array_filter(
            $items,
            static fn(array $item): bool =>
                ($item['type'] ?? '') === 'structural_mismatch' &&
                ($item['blocking'] ?? true) === true
        )),
        'items_to_omit' => $itemstoomit,
        'items' => array_values($items),
        'metrics' => [
            'analysis_seconds' => round(microtime(true) - $started, 6),
            'archive_bytes' => (int)filesize($backup),
            'archive_members_inspected' => count($index['members']),
            'xml_members_extracted' => (int)$cacheinfo['xml_members'],
            'cache_hit' => (bool)$cacheinfo['cache_hit'],
        ],
        'destination_write_performed' => false,
    ];
}

function p6_degradation_approved_file_ids(array $plan): array {
    $ids = [];
    foreach ($plan['items'] ?? [] as $item) {
        if (($item['type'] ?? '') === 'missing_payload' &&
                in_array($item['action'] ?? '', ['omit_known_missing', 'omit_missing_with_warning'], true) &&
                ($item['blocking'] ?? true) === false) {
            $id = (int)($item['file_id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
    }
    ksort($ids, SORT_NUMERIC);
    return $ids;
}

function p6_degradation_allows_structural(array $plan, string $relation): bool {
    foreach ($plan['items'] ?? [] as $item) {
        if (($item['type'] ?? '') === 'structural_mismatch' &&
                ($item['relation'] ?? '') === $relation &&
                ($item['action'] ?? '') === 'delegate_to_moodle_native_restore' &&
                ($item['blocking'] ?? true) === false) {
            return true;
        }
    }
    return false;
}

function p6_load_course_degradation_plan(
    string $phase6,
    string $coursekey,
    string $expectedplansha,
    string $expectedmanifestsha
): array {
    $phase6 = rtrim($phase6, '/\\');
    $planpath = $phase6 . '/course-degradation-plans/plan-' .
        p6_backup_basename($coursekey) . '.json';
    if (!preg_match('/^[a-f0-9]{64}$/', $expectedplansha) ||
            !is_readable($planpath) ||
            hash_file('sha256', $planpath) !== $expectedplansha) {
        throw new RuntimeException('DEGRADATION_COURSE_PLAN_SEAL_INVALID: ' . $coursekey);
    }
    $plan = p5_read_json($planpath);
    if (($plan['course_key'] ?? '') !== $coursekey ||
            ($plan['batch_manifest_sha256'] ?? '') !== $expectedmanifestsha ||
            ($plan['worker_course_precheck'] ?? null) !== true ||
            ($plan['status'] ?? '') === 'blocking' ||
            (int)($plan['blocking_errors'] ?? -1) !== 0) {
        throw new RuntimeException('DEGRADATION_COURSE_PLAN_INVALID: ' . $coursekey);
    }
    return $plan;
}

function p6_load_approved_degradation_plan(
    string $phase6,
    string $coursekey,
    string $expectedapprovalsha,
    string $expectedmanifestsha
): array {
    $phase6 = rtrim($phase6, '/\\');
    $approvalpath = $phase6 . '/degradation_approval.json';
    $batchpath = $phase6 . '/degradation_batch.json';
    if (!is_readable($approvalpath) ||
            hash_file('sha256', $approvalpath) !== $expectedapprovalsha) {
        throw new RuntimeException('DEGRADATION_APPROVAL_SEAL_INVALID');
    }
    $approval = p5_read_json($approvalpath);
    $batch = p5_read_json($batchpath);
    if (($approval['status'] ?? '') !== 'approved' ||
            ($approval['degradation_batch_sha256'] ?? '') !==
                hash_file('sha256', $batchpath) ||
            ($approval['batch_manifest_sha256'] ?? '') !== $expectedmanifestsha ||
            ($batch['batch_manifest_sha256'] ?? '') !== $expectedmanifestsha ||
            ($approval['plans_sha256'] ?? '') !== ($batch['plans_sha256'] ?? '') ||
            (int)($batch['totals']['blocking_errors'] ?? -1) !== 0) {
        throw new RuntimeException('DEGRADATION_APPROVAL_CONTRACT_INVALID');
    }
    $entry = null;
    foreach ($batch['plans'] ?? [] as $candidate) {
        if (($candidate['course_key'] ?? '') === $coursekey) {
            $entry = $candidate;
            break;
        }
    }
    if (!is_array($entry)) {
        throw new RuntimeException('DEGRADATION_COURSE_PLAN_MISSING: ' . $coursekey);
    }
    $planpath = $phase6 . '/' . ltrim((string)$entry['plan_file'], '/\\');
    if (!is_readable($planpath) ||
            hash_file('sha256', $planpath) !== ($entry['plan_sha256'] ?? '')) {
        throw new RuntimeException('DEGRADATION_COURSE_PLAN_SEAL_INVALID: ' . $coursekey);
    }
    $plan = p5_read_json($planpath);
    if (($plan['course_key'] ?? '') !== $coursekey ||
            ($plan['status'] ?? '') === 'blocking' ||
            (int)($plan['blocking_errors'] ?? -1) !== 0) {
        throw new RuntimeException('DEGRADATION_COURSE_PLAN_INVALID: ' . $coursekey);
    }
    return $plan;
}

/** Retira solo filas files.xml aprobadas; nunca toca el MBZ original. */
function p6_apply_degradation_plan_to_extracted_backup(
    string $directory,
    array $plan
): array {
    if (($plan['schema_version'] ?? '') !== '1.1' ||
            ($plan['phase'] ?? '') !== '6-course-degradation-plan' ||
            !in_array($plan['analyzer_version'] ?? '', ['2.3', '2.4', P6_DEGRADATION_ANALYZER_VERSION], true) ||
            ($plan['status'] ?? '') === 'blocking' ||
            (int)($plan['blocking_errors'] ?? 0) !== 0) {
        throw new RuntimeException('DEGRADATION_PLAN_NOT_APPROVED_FOR_CONSUMPTION');
    }
    $approved = p6_degradation_approved_file_ids($plan);
    if (!$approved) {
        return ['omitted_file_ids' => [], 'files_xml_changed' => false];
    }
    $path = rtrim($directory, '/\\') . '/files.xml';
    $removed = [];
    mwt_backup_file_transform($path, static function(DOMElement $node) use ($approved,&$removed): ?DOMElement {
        $id = (int)$node->getAttribute('id');
        if (isset($approved[$id])) { $removed[$id] = true; return null; }
        return $node;
    }, static function() use ($approved,&$removed): void {
        ksort($removed,SORT_NUMERIC);
        if (array_keys($removed) !== array_keys($approved)) {
            throw new RuntimeException('DEGRADATION_APPROVED_FILE_ID_NOT_FOUND');
        }
    });
    return [
        'omitted_file_ids' => array_map('intval', array_keys($removed)),
        'files_xml_changed' => true,
    ];
}

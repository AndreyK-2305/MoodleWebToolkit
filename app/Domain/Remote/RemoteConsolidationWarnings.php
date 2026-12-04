<?php

namespace App\Domain\Remote;

use App\Domain\Artifacts\SensitiveValueRedactor;
use App\Exceptions\RemoteAgentUnavailable;
use App\Exceptions\ToolOperationBlocked;
use App\Models\Execution;
use App\Models\Server;

/** Read-only file references, never the contents of academic files. */
class RemoteConsolidationWarnings
{
    public const COUNTS = ['total_references', 'affected_courses', 'omitted_references', 'pending_references', 'incomplete_documents'];

    public const GROUP_COUNTS = ['total_groups', 'affected_courses', 'created_groups', 'pending_groups', 'affected_submission_rows', 'incomplete_documents'];

    public const INCIDENT_COUNTS = ['total_pending_courses', 'incomplete_documents'];

    /** @return array<string, int>|null */
    public static function summary(mixed $document): ?array
    {
        return self::counts($document, self::COUNTS);
    }

    /** @return array<string, int>|null */
    public static function groupSummary(mixed $document): ?array
    {
        return self::counts($document, self::GROUP_COUNTS);
    }

    /** @return array<string, int>|null */
    public static function incidentSummary(mixed $document): ?array
    {
        return self::counts($document, self::INCIDENT_COUNTS);
    }

    /** @param list<string> $fields
     * @return array<string, int>|null
     */
    private static function counts(mixed $document, array $fields): ?array
    {
        if (! is_array($document)) {
            return null;
        }
        $result = [];
        foreach ($fields as $field) {
            if (! is_int($document[$field] ?? null) || $document[$field] < 0) {
                return null;
            }
            $result[$field] = $document[$field];
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function page(Execution $execution, int $offset): array
    {
        if (! RemoteConsolidationPreparation::selected($execution->toolBinding)) {
            throw new ToolOperationBlocked('La ejecución no corresponde a una consolidación remota.');
        }
        $settings = $execution->toolBinding->configuration_snapshot;
        $server = Server::query()->where('project_id', $execution->project_id)->where('uuid', $settings['server_uuid'])->sole();
        $response = app(RemoteAgent::class)->call(app(RemoteServerConnections::class)->target($server), 'consolidator-warnings',
            [$settings['destination_profile'], (string) $offset], 30);
        $summary = $response->ok ? self::summary($response->data) : null;
        if ($summary === null) {
            throw new ToolOperationBlocked('No se pudo consultar la evidencia de archivos ausentes. Compruebe la conexión y la versión del agente.');
        }
        $items = [];
        foreach (array_slice(is_array($response->data['items'] ?? null) ? $response->data['items'] : [], 0, 20) as $row) {
            if (! is_array($row) || ! preg_match('/^COURSE-[A-Z0-9_-]+-[A-F0-9]{12}$/D', (string) ($row['course_key'] ?? ''))
                || ! in_array($row['state'] ?? null, ['OMITTED', 'PENDING'], true)) {
                continue;
            }
            $item = ['state' => $row['state'], 'course_key' => $row['course_key']];
            foreach (['source_course_id', 'file_id'] as $field) {
                $item[$field] = max(0, (int) ($row[$field] ?? 0));
            }
            foreach (['source', 'filename', 'component', 'filearea', 'contenthash', 'classification'] as $field) {
                $item[$field] = mb_substr(app(SensitiveValueRedactor::class)->redactString((string) ($row[$field] ?? '')), 0, 255);
            }
            $items[] = $item;
        }

        return [...$summary, 'offset' => $offset, 'limit' => 20, 'items' => $items];
    }

    /** @return array<string, mixed> */
    public function groups(Execution $execution, int $offset): array
    {
        if (! RemoteConsolidationPreparation::selected($execution->toolBinding)) {
            throw new ToolOperationBlocked('La ejecución no corresponde a una consolidación remota.');
        }
        $settings = $execution->toolBinding->configuration_snapshot;
        $server = Server::query()->where('project_id', $execution->project_id)->where('uuid', $settings['server_uuid'])->sole();
        $response = app(RemoteAgent::class)->call(app(RemoteServerConnections::class)->target($server), 'consolidator-warnings',
            [$settings['destination_profile'], (string) $offset, 'groups'], 30);
        $summary = $response->ok ? self::groupSummary($response->data) : null;
        if ($summary === null) {
            throw new ToolOperationBlocked('No se pudo consultar la evidencia de grupos provisionales. Compruebe la conexión y la versión del agente.');
        }
        $items = [];
        foreach (array_slice(is_array($response->data['items'] ?? null) ? $response->data['items'] : [], 0, 20) as $row) {
            if (! is_array($row) || ! preg_match('/^COURSE-[A-Z0-9_-]+-[A-F0-9]{12}$/D', (string) ($row['course_key'] ?? ''))
                || ! in_array($row['state'] ?? null, ['CREATED', 'PENDING'], true)
                || ($row['members_created'] ?? null) !== 0 || ($row['manual_review_required'] ?? null) !== true) {
                continue;
            }
            $item = ['state' => $row['state'], 'course_key' => $row['course_key'], 'members_created' => 0, 'manual_review_required' => true];
            foreach (['source_course_id', 'group_id', 'submission_rows'] as $field) {
                $item[$field] = max(0, (int) ($row[$field] ?? 0));
            }
            $item['target_group_id'] = is_int($row['target_group_id'] ?? null) && $row['target_group_id'] > 0 ? $row['target_group_id'] : null;
            foreach (['source', 'name'] as $field) {
                $item[$field] = mb_substr(app(SensitiveValueRedactor::class)->redactString((string) ($row[$field] ?? '')), 0, 255);
            }
            $items[] = $item;
        }

        return [...$summary, 'offset' => $offset, 'limit' => 20, 'items' => $items];
    }

    /** @return array<string, mixed> */
    public function modules(Execution $execution, int $offset): array
    {
        if (! RemoteConsolidationPreparation::selected($execution->toolBinding)) {
            throw new ToolOperationBlocked('La ejecución no corresponde a una consolidación remota.');
        }
        $settings = $execution->toolBinding->configuration_snapshot;
        $server = Server::query()->where('project_id', $execution->project_id)->where('uuid', $settings['server_uuid'])->sole();
        $response = app(RemoteAgent::class)->call(app(RemoteServerConnections::class)->target($server), 'consolidator-warnings',
            [$settings['destination_profile'], (string) $offset, 'modules'], 30);
        $summary = $response->ok ? self::summary($response->data) : null;
        if ($summary === null) {
            throw new ToolOperationBlocked('No se pudo consultar la evidencia de referencias de actividades.');
        }
        $items = [];
        foreach (array_slice(is_array($response->data['items'] ?? null) ? $response->data['items'] : [], 0, 20) as $row) {
            if (! is_array($row) || ! preg_match('/^COURSE-[A-Z0-9_-]+-[A-F0-9]{12}$/D', (string) ($row['course_key'] ?? ''))
                || ($row['module_type'] ?? null) !== 'scorm' || ! in_array($row['state'] ?? null, ['OMITTED', 'PENDING'], true)) {
                continue;
            }
            $items[] = ['course_key' => $row['course_key'], 'state' => $row['state'], 'module_type' => 'scorm',
                'source_course_id' => max(0, (int) ($row['source_course_id'] ?? 0)), 'source_module_id' => max(0, (int) ($row['source_module_id'] ?? 0)),
                'source' => preg_match('/^[a-z0-9_-]{1,64}$/D', (string) ($row['source'] ?? '')) ? $row['source'] : '',
                'approved' => ($row['approved'] ?? false) === true];
        }

        return [...$summary, 'offset' => $offset, 'limit' => 20, 'items' => $items];
    }

    /** @return array<string, mixed> */
    public function incidents(Execution $execution, int $offset): array
    {
        if (! RemoteConsolidationPreparation::selected($execution->toolBinding)) {
            throw new ToolOperationBlocked('La ejecución no corresponde a una consolidación remota.');
        }
        $settings = $execution->toolBinding->configuration_snapshot;
        $server = Server::query()->where('project_id', $execution->project_id)->where('uuid', $settings['server_uuid'])->sole();
        $response = app(RemoteAgent::class)->call(app(RemoteServerConnections::class)->target($server), 'consolidator-warnings',
            [$settings['destination_profile'], (string) $offset, 'incidents'], 30);
        $summary = $response->ok ? self::incidentSummary($response->data) : null;
        if ($summary === null) {
            throw new ToolOperationBlocked('No se pudieron consultar los motivos de los cursos pendientes. Compruebe la conexión y la versión del agente.');
        }
        $codes = ['PHP_MEMORY_EXHAUSTED', 'DISK_SPACE_EXHAUSTED', 'LEGACY_RANDOM_STAMP_CONFLICT', 'LEGACY_RANDOM_SLOT_MISMATCH',
            'LEGACY_ACTIVITY_MAPPING_UNRESOLVED', 'LOCAL_ALIAS_PAYLOAD_MISSING', 'ASSIGNMENT_SUBMISSIONS_DIFFER',
            'SHARED_FILE_CREATION_FAILED', 'SOURCE_PAYLOAD_MISSING', 'UNCLASSIFIED_RESTORE_FAILURE', 'INTERNAL_FILE_PAYLOAD_UNVERIFIED',
            'QUIZ_ATTEMPTS_DIFFER', 'MODULE_FILES_DIFFER', 'QUIZ_TRANSPORT_UNEXPLAINED', 'QUESTION_BANK_CONTENT_GUARD',
            'BACKUP_ACTIVITY_DIRECTORY_MISSING', 'SOURCE_MODULE_REFERENCE_INVALID', 'LOCAL_FILE_CREATION_FAILED'];
        $items = [];
        foreach (array_slice(is_array($response->data['items'] ?? null) ? $response->data['items'] : [], 0, 20) as $row) {
            if (! is_array($row) || ! preg_match('/^COURSE-[A-Z0-9_-]+-[A-F0-9]{12}$/D', (string) ($row['course_key'] ?? ''))
                || ! in_array($row['code'] ?? null, $codes, true)) {
                continue;
            }
            $item = ['course_key' => $row['course_key'], 'code' => $row['code'],
                'source_course_id' => max(0, (int) ($row['source_course_id'] ?? 0)),
                'safe_to_retry' => is_bool($row['safe_to_retry'] ?? null) ? $row['safe_to_retry'] : null];
            foreach (['source', 'stage', 'error_class'] as $field) {
                $value = (string) ($row[$field] ?? '');
                $item[$field] = preg_match('/^[a-zA-Z0-9_\\\\-]{0,100}$/D', $value) ? $value : '';
            }
            $items[] = $item;
        }

        try {
            $recoveryOptions = app(RemoteCourseRecoveryDecision::class)->pending($execution, array_column($items, 'course_key'));
        } catch (ToolOperationBlocked|RemoteAgentUnavailable) {
            $recoveryOptions = [];
        }
        foreach ($items as &$item) {
            $item += $recoveryOptions[$item['course_key']] ?? [];
        }
        unset($item);

        return [...$summary, 'offset' => $offset, 'limit' => 20, 'items' => $items];
    }
}

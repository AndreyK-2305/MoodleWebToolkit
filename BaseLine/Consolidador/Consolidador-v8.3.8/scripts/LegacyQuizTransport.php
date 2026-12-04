<?php
declare(strict_types=1);
require_once __DIR__ . '/LegacyQuizCapacity.php';

/** Extend RC5's transport projection only for its four-field legacy schema. */
function p6_legacy_quiz_transport_projection(array $rows, array $candidates, array $modules,
        array $primary, array $names, array &$evidence, bool $overlappingAliases = false): array {
    $fields = ['activity_key', 'source_user_id', 'state', 'sumgrades'];
    $signature = static function(array $row): string {
        return json_encode([(int)$row['source_user_id'], (string)$row['state'],
            p5_relation_canonical_value('sumgrades', $row['sumgrades'])], JSON_THROW_ON_ERROR);
    };
    $sources = []; $required = []; $rebuilt = [];
    foreach ($rows as $row) {
        $keys = array_keys($row); sort($keys, SORT_STRING);
        if ($keys !== $fields) { throw new RuntimeException('QUIZ_ATTEMPT_LEGACY_ALIAS_SCHEMA_UNSUPPORTED'); }
        $key = (string)$row['activity_key'];
        $ids = array_values(array_unique(array_map('intval', $primary[$key] ?? [])));
        if ($overlappingAliases) {
            $ids = array_values(array_unique(array_merge($ids, array_map('intval', $names[$key] ?? []))));
        } elseif (count($ids) !== 1) {
            $ids = array_values(array_unique(array_map('intval', $names[$key] ?? $ids)));
        }
        $ids = array_values(array_filter($ids, static fn(int $id): bool => isset($modules[$id]) &&
            p5_norm((string)$modules[$id]['modname']) === 'quiz'));
        sort($ids, SORT_NUMERIC);
        $semantic = $signature($row); $group = implode('|', $ids);
        $sources[$semantic][$group] ??= ['count' => 0, 'modules' => $ids];
        $sources[$semantic][$group]['count']++;
    }
    foreach ($candidates as $candidate) {
        if ((int)($candidate['preview'] ?? 0) !== 0) {
            throw new RuntimeException('QUIZ_ATTEMPT_TRANSPORT_PREVIEW_UNEXPECTED');
        }
        $id = (int)($candidate['_source_module_id'] ?? 0);
        if (!isset($modules[$id]) || p5_norm((string)$modules[$id]['modname']) !== 'quiz' || !$rows) {
            throw new RuntimeException('QUIZ_ATTEMPT_TRANSPORT_UNEXPLAINED');
        }
        $semantic = $signature($candidate);
        $required[$semantic][$id] = ($required[$semantic][$id] ?? 0) + 1;
        $rebuilt[] = p5_rebuilt_relation_row($rows[0], $candidate, $modules, 'quiz_attempts');
    }
    foreach ($required as $semantic => $counts) {
        if (!p6_legacy_quiz_capacity_covers(array_values($sources[$semantic] ?? []), $counts)) {
            throw new RuntimeException('QUIZ_ATTEMPT_TRANSPORT_UNEXPLAINED: legacy aliases do not cover every transported attempt.');
        }
    }
    $excluded = count($rows) - count($rebuilt);
    if ($excluded < 0) { throw new RuntimeException('QUIZ_ATTEMPT_TRANSPORT_UNEXPLAINED'); }
    usort($rebuilt, static fn(array $a, array $b): int => strcmp(json_encode($a), json_encode($b)));
    $evidence['quiz_attempt_projection'] = ['relation' => 'quiz_attempts', 'mode' => 'legacy_transport_projection',
        'inventory_rows' => count($rows), 'backup_rows' => count($rebuilt), 'effective_rows' => count($rebuilt),
        'excluded_legacy_rows' => $excluded, 'backup_preview_rows' => 0,
        'status' => $excluded > 0 ? 'projected_from_transport' : 'matched',
        'legacy_alias_resolution' => 'capacity_proved_from_transport',
        'overlapping_idnumber_and_title_aliases' => $overlappingAliases,
        'transported_attempts_covered_without_reusing_inventory_rows' => true];
    return $rebuilt;
}

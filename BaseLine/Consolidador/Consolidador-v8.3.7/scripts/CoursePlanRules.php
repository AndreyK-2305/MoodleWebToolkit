<?php
// Pure rules shared by planning and verification; no Moodle writes.
declare(strict_types=1);

/** Allocate stable operational codes, preserving every original academic name. */
function p6_course_code_allocations(array $inventories, array $aliases): array {
    $groups = [];
    foreach ($inventories as $source => $inventory) {
        foreach ($inventory['courses'] ?? [] as $course) {
            $key = $source . '|' . (int)$course['source_course_id'];
            try {
                $base = p5_course_marker((string)$aliases[$source], (string)$course['shortname']);
            } catch (Throwable $error) {
                // The planner retains its existing explicit validation for invalid source names.
                continue;
            }
            $groups[p5_norm($base)][$key] = ['code' => $base, 'id' => (int)$course['source_course_id'],
                'alias' => (string)$aliases[$source]];
        }
    }
    ksort($groups, SORT_STRING);
    $result = [];
    $reserved = array_fill_keys(array_keys($groups), true);
    foreach ($groups as $group) {
        foreach ($group as $key => $entry) {
            $code = $entry['code'];
            $resolution = 'source_alias_code';
            if (count($group) > 1) {
                $suffix = '-' . $entry['id'];
                $prefix = $entry['alias'] . '-';
                $academic = p5_norm(substr($code, strlen($prefix)));
                $code = $prefix . mb_substr($academic, 0, 100 - mb_strlen($prefix . $suffix)) . $suffix;
                // Never invent another suffix if even the explicit source identifier collides.
                if (isset($reserved[p5_norm($code)])) {
                    throw new RuntimeException('El código con ID de origen también colisiona: ' . $code . '. Requiere revisión manual.');
                }
                $reserved[p5_norm($code)] = true;
                $resolution = 'collision_source_id';
            }
            $result[$key] = ['code' => $code, 'resolution' => $resolution];
        }
    }
    return $result;
}

/** Keep each enrolment instance, collapsing only an explicitly approved identity convergence. */
function p6_enrolment_multiset(array $rows, array $convergences): array {
    $targets = [];
    foreach ($rows as $row) {
        $target = (int)$row['target_user_id'];
        $source = (int)$row['source_user_id'];
        $method = mb_strtolower(trim((string)$row['enrol_method']));
        $signature = $method . '|' . (int)$row['enrol_status'];
        $targets[$target][$source][] = ['signature' => $signature, 'row' => [
            'target_user_id' => $target, 'target_username' => (string)$row['target_username'],
            'enrol_method' => $method, 'enrol_status' => (int)$row['enrol_status'],
        ]];
    }
    ksort($targets, SORT_NUMERIC);
    $result = [];
    foreach ($targets as $target => $accounts) {
        ksort($accounts, SORT_NUMERIC);
        $reference = null;
        foreach ($accounts as $entries) {
            usort($entries, static fn(array $a, array $b): int => $a['signature'] <=> $b['signature']);
            $signature = array_column($entries, 'signature');
            if ($reference !== null && $reference !== $signature) {
                throw new RuntimeException('La convergencia contiene matrículas no equivalentes.');
            }
            $reference = $signature;
        }
        if (count($accounts) > 1) {
            $approved = $convergences[$target]['source_user_ids_parsed'] ?? [];
            sort($approved, SORT_NUMERIC);
            if ($approved !== array_keys($accounts)) {
                throw new RuntimeException('Las matrículas convergen sin una fusión aprobada para estas cuentas.');
            }
        }
        $entries = reset($accounts);
        usort($entries, static fn(array $a, array $b): int => $a['signature'] <=> $b['signature']);
        foreach ($entries as $entry) {
            $result[] = $entry['row'];
        }
    }
    return $result;
}

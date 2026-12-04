<?php
declare(strict_types=1);

/** Match Moodle's restore: highest attempt per user/group, without rewriting or discarding historical rows. */
function p5_effective_submission_rows(array $records, array $base): array {
    $modern = true;
    foreach ($records as $row) {
        if ($row['group_id'] === null || $row['attempt_number'] === null) { $modern = false; break; }
    }
    $latest = [];
    if ($modern) {
        foreach ($records as $row) {
            if ($row['source_user_id'] < 0 || $row['group_id'] < 0 || $row['attempt_number'] < 0 ||
                    ($row['source_user_id'] > 0 && $row['group_id'] > 0)) {
                throw new RuntimeException('ASSIGN_SUBMISSION_PARTITION_INVALID');
            }
            $key = $row['source_user_id'].':'.$row['group_id'];
            if (isset($latest[$key]) && $latest[$key]['attempt_number'] === $row['attempt_number']) {
                throw new RuntimeException('ASSIGN_SUBMISSION_ATTEMPT_AMBIGUOUS');
            }
            if (!isset($latest[$key]) || $row['attempt_number'] > $latest[$key]['attempt_number']) { $latest[$key] = $row; }
        }
        $records = array_values($latest);
    } else {
        $records = array_values(array_filter($records, static fn(array $row): bool =>
            $row['latest'] === null || $row['latest'] === 1));
    }
    $result = [];
    foreach ($records as $row) {
        if ($row['status'] !== 'new') {
            $result[] = $base + ['source_user_id' => $row['source_user_id'], 'status' => $row['status']];
        }
    }
    return $result;
}

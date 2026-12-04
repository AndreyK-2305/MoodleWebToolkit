<?php
declare(strict_types=1);

defined('MOODLE_INTERNAL') || die();

/** A failed attempt never promotes its residual course into the prior inventory. */
function p5_failed_restore_state(array $state, ?array $beforeids, int $courseid, bool $residualexists): array {
    $state['mode'] = $residualexists ? 'restore_in_progress' : 'restore_new';
    $state['target_course_id'] = $residualexists ? $courseid : null;
    $state['before_course_ids'] = $beforeids ?? $state['before_course_ids'] ?? [];
    $state['destination_write_performed'] = false;
    return $state;
}

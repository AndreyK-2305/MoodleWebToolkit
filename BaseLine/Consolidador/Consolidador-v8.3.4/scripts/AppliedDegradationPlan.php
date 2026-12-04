<?php
declare(strict_types=1);

/** Applied courses retain the exact sealed plan used by their existing checkpoint. */
function p6_applied_degradation_plan_matches(array $plan, array $checkpoint, array $dependencies, string $plansha): bool {
    if (($checkpoint['checkpoint_status'] ?? '') !== 'applied' ||
            ($checkpoint['course_key'] ?? '') !== ($plan['course_key'] ?? null) ||
            ($checkpoint['source_backup_sha256'] ?? '') !== ($dependencies['course_backup_sha256'] ?? null) ||
            ($checkpoint['manifest_sha256'] ?? '') !== ($dependencies['batch_manifest_sha256'] ?? null) ||
            ($checkpoint['degradation_plan_sha256'] ?? '') !== $plansha ||
            !preg_match('/^[a-f0-9]{64}$/D', $plansha) ||
            ($plan['schema_version'] ?? '') !== '1.1' ||
            !in_array($plan['analyzer_version'] ?? '', ['2.3', '2.4'], true) ||
            ($plan['worker_course_precheck'] ?? null) !== true ||
            (int)($plan['blocking_errors'] ?? -1) !== 0) {
        return false;
    }
    foreach ($dependencies as $field => $expected) {
        if (($plan[$field] ?? null) !== $expected) { return false; }
    }
    return true;
}

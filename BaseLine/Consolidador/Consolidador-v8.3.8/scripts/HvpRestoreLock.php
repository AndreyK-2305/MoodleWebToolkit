<?php
declare(strict_types=1);

/** HVP library files use a shared system context across otherwise independent courses. */
function p6_acquire_hvp_restore_lock(array $courseplan, callable $acquire): array {
    $modules = array_filter(explode('|', (string)($courseplan['module_types'] ?? '')));
    if (!in_array('hvp', $modules, true)) {
        return ['lock' => null, 'wait_seconds' => 0.0];
    }
    $started = microtime(true);
    $lock = $acquire('hvp-shared-libraries');
    if (!$lock) {
        throw new RuntimeException('HVP_SHARED_LIBRARY_LOCK_TIMEOUT');
    }
    return ['lock' => $lock, 'wait_seconds' => round(microtime(true) - $started, 6)];
}

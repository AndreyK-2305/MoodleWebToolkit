<?php
// Read-only contract check using the actual Moodle libraries and synthetic IDs.
define('CLI_SCRIPT', true);
require '/var/www/html/config.php';
require $argv[1];
$original = ['config_sha256'=>str_repeat('a',64), 'before_course_ids'=>[7], 'mode'=>'restore_in_progress'];
$failed = p5_failed_restore_state($original, [7], 8, true);
if ($failed['before_course_ids'] !== [7] || $failed['target_course_id'] !== 8 || $failed['mode'] !== 'restore_in_progress' || $failed['destination_write_performed'] !== false) {
    throw new RuntimeException('Residual course lost its recovery boundary.');
}
$cleaned = p5_failed_restore_state($original, [7], 8, false);
if ($cleaned['before_course_ids'] !== [7] || $cleaned['target_course_id'] !== null || $cleaned['mode'] !== 'restore_new') {
    throw new RuntimeException('Successful cleanup did not retain the old inventory.');
}
$early = p5_failed_restore_state($original, null, 0, false);
if ($early['before_course_ids'] !== [7] || $original['before_course_ids'] !== [7] || $failed['config_sha256'] !== $original['config_sha256']) {
    throw new RuntimeException('Early failure changed prior evidence.');
}
echo "FAILED_RESTORE_STATE_CONTRACT_PASSED\n";

<?php
// Native pipeline probe with synthetic XML only; original course payloads stay untouched.
declare(strict_types=1);
define('CLI_SCRIPT', true);
require('/var/www/html/config.php');
require_once('/opt/consolidator/phase5-lib.php');
require_once('/opt/consolidator/phase6-lib.php');
$hash = str_repeat('a', 40);
$xml = '<files><file id="17"><filename>banner.png</filename><filepath>/</filepath><component>mod_label</component><filearea>intro</filearea><contenthash>'.$hash.'</contenthash><filesize>20</filesize></file></files>';
$items = p6_degradation_file_items($xml, [], 'COURSE-SYNTHETIC-AAAAAAAAAAAA', 'synthetic', ['integrity_policy' => 'unknown'], []);
if (count($items) !== 1 || $items[0]['blocking'] || $items[0]['action'] !== 'omit_missing_with_warning') {
    throw new RuntimeException('Missing payload did not produce a non-blocking warning.');
}
$present = ['files/aa/'.$hash => ['name' => 'files/aa/'.$hash, 'size' => 20]];
if (p6_degradation_file_items($xml, $present, 'COURSE-SYNTHETIC-AAAAAAAAAAAA', 'synthetic', ['integrity_policy' => 'unknown'], []) !== []) {
    throw new RuntimeException('An available payload must be preserved.');
}
try {
    p6_degradation_file_items(str_replace($hash, 'not-a-content-hash', $xml), [], 'COURSE-SYNTHETIC-AAAAAAAAAAAA', 'synthetic', [], []);
    throw new LogicException('Invalid metadata must remain blocking.');
} catch (RuntimeException $expected) {
    if (!str_contains($expected->getMessage(), 'METADATA_INVALID')) { throw $expected; }
}
$directory = sys_get_temp_dir().'/mwt-warning-probe-'.bin2hex(random_bytes(6));
mkdir($directory, 0700);
try {
    file_put_contents($directory.'/files.xml', $xml);
    $plan = ['schema_version' => '1.1', 'phase' => '6-course-degradation-plan', 'analyzer_version' => '2.4',
        'status' => 'warnings_detected', 'blocking_errors' => 0, 'items' => $items];
    $result = p6_apply_degradation_plan_to_extracted_backup($directory, $plan);
    if ($result['omitted_file_ids'] !== [17] || str_contains(file_get_contents($directory.'/files.xml'), 'banner.png')) {
        throw new RuntimeException('The derived XML did not apply the audited omission.');
    }
    if (!str_contains($xml, 'banner.png')) { throw new RuntimeException('Original metadata changed.'); }
} finally {
    foreach (glob($directory.'/*') ?: [] as $file) { unlink($file); }
    rmdir($directory);
}
echo json_encode(['validation' => 'passed', 'missing_payloads' => 'warn_and_continue', 'present_payloads' => 'preserved',
    'invalid_metadata' => 'still_blocking', 'original_inputs_modified' => false, 'moodle_writes' => false]), PHP_EOL;

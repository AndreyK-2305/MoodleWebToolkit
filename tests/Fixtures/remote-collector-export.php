<?php

// A three-course source with a controlled failure. It uses the actual Collector
// manifest and checkpoint readers; no Moodle database or AWS account is needed.
define('COLLECTOR_SOURCE_EXPORT_LIBRARY_ONLY', true);
require __DIR__.'/../../BaseLine/Recolector/Recolector-v7.4.2/scripts/source-export.php';

$output = '';
foreach ($argv as $argument) {
    if (str_starts_with($argument, '--output-dir=')) {
        $output = substr($argument, strlen('--output-dir='));
    }
}
$config = $argv[count($argv) - 1];
if (is_file(dirname($config).'/fail-memory')) {
    error_reporting(0);
    ini_set('display_errors', '0');
    ini_set('memory_limit', '32M');
    str_repeat('x', 64 * 1024 * 1024);
}
$package = basename($argv[count($argv) - 2], '.zip');
$work = $output.'/.moodle-collector-work-'.$package;
foreach (['cursos', 'inventarios', 'checkpoints'] as $directory) {
    if (! is_dir($work.'/'.$directory)) {
        mkdir($work.'/'.$directory, 0700, true);
    }
}
$artifacts = [];
foreach (['identidades.json', 'inventario-origen.json', 'plugins.json'] as $name) {
    $artifacts[$name] = $work.'/'.$name;
}
$manifestPath = $work.'/run-manifest.json';
if (is_file($manifestPath)) {
    $manifest = export_validate_run_manifest($manifestPath, $package, '7.4.2-linux', $config, $artifacts);
} else {
    foreach ($artifacts as $path) {
        file_put_contents($path, '{}');
    }
    $manifest = export_run_manifest($manifestPath, $package, '7.4.2-linux', $config, $artifacts);
}
$fingerprint = $manifest['run_fingerprint'];
$created = $reused = $completed = 0;
$finish = is_file(dirname($config).'/allow-complete');
foreach ([1, 2, 3] as $course) {
    if (! $finish && $course === 3) {
        break;
    }
    $key = export_course_key($package, $course);
    $base = strtolower($key);
    $backup = 'cursos/'.$base.'.mbz';
    $inventory = 'inventarios/inventory-'.$base.'.json';
    if (export_fast_checkpoint($work, $package, $course, $fingerprint) !== null) {
        $reused++;
        echo "COURSE_RESUMED_FAST course_id=$course\n";
    } else {
        file_put_contents($work.'/'.$backup, 'course:'.$course);
        file_put_contents($work.'/'.$inventory, '{}');
        clearstatcache();
        export_atomic_json($work.'/checkpoints/checkpoint-'.$base.'.json', [
            'schema_version' => '1.0', 'package_type' => 'moodle-consolidation-source-course',
            'source_id' => $package, 'course_key' => $key, 'source_course_id' => $course,
            'run_fingerprint' => $fingerprint, 'status' => 'prepared',
            'backup_file' => $backup, 'inventory_file' => $inventory,
            'backup_sha256' => hash_file('sha256', $work.'/'.$backup),
            'inventory_sha256' => hash_file('sha256', $work.'/'.$inventory),
            'backup_bytes' => filesize($work.'/'.$backup), 'backup_mtime' => filemtime($work.'/'.$backup),
            'inventory_bytes' => filesize($work.'/'.$inventory), 'inventory_mtime' => filemtime($work.'/'.$inventory),
        ]);
        $created++;
        echo "COURSE_CREATED course_id=$course\n";
    }
    $completed++;
}
$progress = ['stage' => 'course-backups', 'total_courses' => 3, 'completed_courses' => $completed,
    'created_courses' => $created, 'reused_courses' => $reused, 'resumed_courses' => $reused,
    'failed_courses' => $finish ? 0 : 1];
export_atomic_json($work.'/export-progress.json', $progress);
export_atomic_json($output.'/'.$package.'.status.json', [...$progress, 'state' => $finish ? 'success' : 'error']);
exit($finish ? 0 : 1);

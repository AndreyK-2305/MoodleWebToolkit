<?php
// Read-only API probe on the actual target. Never creates a course or a backup.
define('CLI_SCRIPT', true);
require '/var/www/html/config.php';
require_once $CFG->dirroot.'/backup/util/includes/restore_includes.php';
try {
    $loaded = 0;
    foreach (core_component::get_plugin_list('theme') as $name => $path) {
        $file = $path.'/backup/moodle2/backup_theme_'.$name.'_plugin.class.php';
        if (is_file($file)) {
            require_once $file;
            $loaded++;
        }
    }
    if (($argv[1] ?? '') === 'control') {
        throw new RuntimeException('Control did not reproduce the missing class.');
    }
    if (!class_exists('backup_theme_degrade_module_element', false) || !class_exists('backup_nested_element', false)) {
        throw new RuntimeException('The expected backup dependencies were not loaded.');
    }
    echo json_encode(['status'=>'PASSED','theme_hooks_loaded'=>$loaded,'bootstrap'=>'backup_nested_element','academic_writes'=>false]), PHP_EOL;
} catch (Throwable $error) {
    if (($argv[1] ?? '') === 'control' && $error->getMessage() === 'Class "backup_nested_element" not found') {
        echo "CONTROL_MISSING_BACKUP_DEPENDENCY_REPRODUCED\n";
        exit(0);
    }
    throw $error;
}

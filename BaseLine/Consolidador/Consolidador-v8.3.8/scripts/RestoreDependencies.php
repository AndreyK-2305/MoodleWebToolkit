<?php
declare(strict_types=1);

// Some theme restore hooks declare a backup_nested_element subclass. Resolve
// the official backup dependency when it is requested, without changing plugins.
// This also runs as the scoped CLI bootstrap for immutable 8.3.2 executions.
if (PHP_SAPI !== 'cli') {
    return;
}
spl_autoload_register(static function (string $class): void {
    if (strtolower($class) !== 'backup_nested_element') {
        return;
    }
    global $CFG;
    if (defined('MOODLE_INTERNAL') && isset($CFG->dirroot)) {
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
    }
}, true, true);

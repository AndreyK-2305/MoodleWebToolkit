<?php
declare(strict_types=1);
// Execute the existing semantic acceptance cases against the streaming path.
foreach (['rc22-legacy-random-normalization.php','rc23-random-normalization.php'] as $fixture) {
    $source = file_get_contents(__DIR__ . '/' . $fixture);
    $source = str_replace('__DIR__',var_export(__DIR__,true),$source);
    $source = str_replace("define('MOODLE_INTERNAL', true);", "define('MOODLE_INTERNAL', true);\nrequire_once " .
        var_export(__DIR__ . '/../scripts/P6RandomStream.php',true) . ';',$source);
    $source = str_replace('p6_normalize_legacy_random_questions(', 'p6_normalize_legacy_random_questions_stream(', $source);
    $temporary = tempnam(sys_get_temp_dir(),'mwt-stream-cases-');
    file_put_contents($temporary,$source);
    try {
        passthru(escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M ' . escapeshellarg($temporary),$status);
        if ($status !== 0) { throw new RuntimeException('STREAM_SEMANTIC_ACCEPTANCE_FAILED ' . $fixture); }
    } finally { unlink($temporary); }
}
echo "RANDOM_STREAM_EQUIVALENCE_OK\n";

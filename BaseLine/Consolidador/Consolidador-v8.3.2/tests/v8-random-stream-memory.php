<?php
declare(strict_types=1);
define('MOODLE_INTERNAL',true);
$root = sys_get_temp_dir() . '/mwt-stream-memory-' . bin2hex(random_bytes(8));
mkdir($root,0770,true);
$CFG = (object)['libdir'=>__DIR__.'/fixtures','dataroot'=>$root . '/data'];
mkdir($CFG->dataroot);
class core_text {
    public static function strtolower(string $v): string { return strtolower($v); }
    public static function strlen(string $v): int { return strlen($v); }
}
require_once __DIR__.'/../scripts/phase5-lib.php';
require_once __DIR__.'/../scripts/phase6-random-normalization.php';
require_once __DIR__.'/../scripts/NormalizationEvidence.php';
$path = $root . '/questions.xml';
$output = fopen($path,'wb');
fwrite($output,'<?xml version="1.0"?><question_categories><question_category id="42"><parent>0</parent><name>top</name><question_bank_entries>');
$count = 300000;
for ($id=1;$id<=$count;$id++) {
    fwrite($output,'<question_bank_entry id="'.$id.'"><question_versions><question_version id="'.$id.'"><question id="'.$id.'"><qtype>random</qtype><stamp>same-logical-stamp</stamp><questiontext>0</questiontext><name>'.str_repeat('synthetic',12).'</name></question></question_version></question_versions></question_bank_entry>');
}
fwrite($output,'</question_bank_entries></question_category><question_category id="43"><parent>1</parent><name>Academic</name><question_bank_entries><question_bank_entry id="9999999"><question_versions><question_version id="9999999"><question id="9999999"><qtype>multichoice</qtype><questiontext><![CDATA[Preserve <academic> & content]]></questiontext></question></question_version></question_versions></question_bank_entry></question_bank_entries></question_category></question_categories>');
fclose($output);
$bytes = filesize($path);
$before = hash_file('sha256',$path);
$result = p6_normalize_legacy_random_questions($root);
$evidence = $result['legacy_random_identifier_evidence'] ?? null;
if ($result['legacy_random_removed'] !== $count || $result['legacy_random_logical_stamps'] !== 1 ||
        $result['normalization_implementation'] !== 'xmlreader_sqlite_stream' ||
        !is_array($evidence) || hash_file('sha256',$evidence['file']) !== $evidence['sha256'] ||
        $result['legacy_random_question_ids'] !== [] || $result['legacy_random_identifiers_inline_complete'] !== false ||
        !str_contains(file_get_contents($path),'Preserve <academic> & content') ||
        $result['questions_xml_sha256_before'] !== $before) {
    throw new RuntimeException('STREAM_MEMORY_ACCEPTANCE_FAILED');
}
p6_verify_normalization_evidence($result);
file_put_contents($evidence['file'],"tamper",FILE_APPEND);
$blocked = false;
try { p6_verify_normalization_evidence($result); }
catch (RuntimeException $error) { $blocked = str_contains($error->getMessage(),'INTEGRITY_FAILED'); }
if (!$blocked) { throw new RuntimeException('CHANGED_IDENTIFIER_EVIDENCE_NOT_DETECTED'); }
$handle = fopen($evidence['file'],'c+b'); ftruncate($handle,$evidence['bytes']); fclose($handle);
p6_verify_normalization_evidence($result);
$status = file_get_contents('/proc/self/status');
preg_match('/VmHWM:\s+(\d+) kB/',$status,$match);
$rss = (int)($match[1] ?? 0) * 1024;
if ($rss <= 0 || $rss > 128 * 1024 * 1024) { throw new RuntimeException('STREAM_RESIDENT_MEMORY_BOUND_FAILED ' . $rss); }
echo json_encode(['status'=>'STREAM_MEMORY_OK','input_bytes'=>$bytes,'physical_random_rows'=>$count,
    'peak_resident_bytes'=>$rss,'php_peak_bytes'=>memory_get_peak_usage(true),'evidence_bytes'=>$evidence['bytes']]),PHP_EOL;
// Linux synthetic workspace only; retain no large fixtures after acceptance.
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
foreach ($iterator as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
rmdir($root);

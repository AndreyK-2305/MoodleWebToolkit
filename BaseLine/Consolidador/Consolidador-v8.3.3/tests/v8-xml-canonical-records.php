<?php
declare(strict_types=1);
define('MOODLE_INTERNAL',true);
require_once __DIR__.'/../scripts/BackupFileXml.php';
require_once __DIR__.'/../scripts/phase6-random-normalization.php';
require_once __DIR__.'/../scripts/P6RandomStream.php';
$root = sys_get_temp_dir().'/mwt-canonical-'.bin2hex(random_bytes(8));
mkdir($root);
$file = $root.'/files.xml';
file_put_contents($file,'<files><file id="1"><filename>exact.pdf</filename></file></files>');
foreach (mwt_backup_file_records($file) as $node) {
    if ($node->C14N() === '' || !str_contains($node->C14N(),'exact.pdf')) { throw new RuntimeException('DETACHED_CANONICAL_RECORD'); }
}
$path = $root.'/questions.xml';
$xml = '<question_categories><question_category id="1"><question_bank_entries><question_bank_entry id="2"><question_versions><question_version><question id="3"><qtype>multichoice</qtype><questiontext>Original</questiontext></question></question_version></question_versions></question_bank_entry></question_bank_entries></question_category></question_categories>';
file_put_contents($path,$xml);
$reader = mwt_question_xml_open($path);
while ($reader->read()) { if ($reader->nodeType === XMLReader::ELEMENT && $reader->name==='question') { $node=mwt_xml_record_node($reader);break; } }
$digest = hash_init('sha256');p6_stream_question_digest($digest,$node);$academic=['nonrandom_count'=>1,'nonrandom_sha256'=>hash_final($digest)];$reader->close();
file_put_contents($path,str_replace('Original','Altered',$xml));
$db=new PDO('sqlite::memory:');$db->exec('CREATE TABLE questions(id INTEGER PRIMARY KEY); CREATE TABLE entries(id INTEGER PRIMARY KEY)');
$blocked=false;
try { p6_stream_verify_questions($path,$db,$academic); }
catch (RuntimeException $error) { $blocked=str_contains($error->getMessage(),'nonrandom_question_content_changed'); }
if (!$blocked) { throw new RuntimeException('CHANGED_ACADEMIC_CONTENT_NOT_DETECTED'); }
unlink($file);unlink($path);rmdir($root);
echo "XML_CANONICAL_RECORDS_OK content_mutation=blocked\n";

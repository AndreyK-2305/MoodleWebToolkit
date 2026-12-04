<?php
declare(strict_types=1);
define('CLI_SCRIPT',true);
if (getenv('MWT_MOODLE_CONFIG')) { require getenv('MWT_MOODLE_CONFIG'); }
else {
    define('MOODLE_INTERNAL',true);
    $CFG = (object)['libdir'=>__DIR__.'/fixtures'];
}
require_once __DIR__.'/../scripts/phase5-lib.php';
require_once __DIR__.'/../scripts/phase6-lib.php';
require_once __DIR__.'/../scripts/phase6-effective-inventory.php';
require_once __DIR__.'/../scripts/BackupFileXml.php';
if (!class_exists('file_storage')) {
    class file_storage {
        public static function pack_reference(array $v): string { return base64_encode(json_encode($v,JSON_THROW_ON_ERROR)); }
        public static function unpack_reference(string $v): array { return json_decode(base64_decode($v,true),true,512,JSON_THROW_ON_ERROR); }
    }
}
function stream_file_assert(bool $test,string $message): void {
    if (!$test) { throw new RuntimeException('FILE_XML_STREAM_FAILED ' . $message); }
}
function stream_file_node(int $id,array $values): string {
    $xml = '<file id="'.$id.'">';
    foreach ($values as $key=>$value) { $xml .= '<'.$key.'>'.htmlspecialchars((string)$value,ENT_XML1|ENT_QUOTES,'UTF-8').'</'.$key.'>'; }
    return $xml . '</file>';
}
$root = sys_get_temp_dir().'/mwt-file-stream-'.bin2hex(random_bytes(8));
mkdir($root,0770,true);
$payload = 'synthetic-file-payload';
$hash = sha1($payload);
mkdir($root.'/files/'.substr($hash,0,2),0770,true);
file_put_contents($root.'/files/'.substr($hash,0,2).'/'.$hash,$payload);
$base = ['contextid'=>600,'component'=>'mod_resource','filearea'=>'content','itemid'=>0,'filepath'=>'/',
    'filename'=>'original.pdf','userid'=>0,'filesize'=>strlen($payload),'contenthash'=>$hash,
    'repositorytype'=>'$@NULL@$','repositoryid'=>'$@NULL@$','reference'=>'$@NULL@$'];
$reference = array_intersect_key($base,array_flip(['contextid','component','filearea','itemid','filepath','filename']));
$native = array_replace($base,['filename'=>'native-alias.pdf','repositorytype'=>'local','repositoryid'=>8,
    'reference'=>file_storage::pack_reference($reference)]);
$unresolved = array_replace($native,['filename'=>'materialized.pdf','reference'=>file_storage::pack_reference(array_replace($reference,['contextid'=>601]))]);
$path = $root.'/files.xml';
file_put_contents($path,'<files>'.stream_file_node(40,$base).stream_file_node(41,$native).
    stream_file_node(42,$unresolved).stream_file_node(42,$unresolved).'</files>');
$beforeRecords = [];
foreach (mwt_backup_file_records($path) as $node) { $beforeRecords[] = $node->C14N(); }
$result = p6_materialize_unresolvable_local_aliases($root);
stream_file_assert($result['materialized_count']===2,'both physical occurrences of the unresolved alias are materialized');
$afterRecords = [];
foreach (mwt_backup_file_records($path) as $node) {
    $afterRecords[] = $node->C14N();
    if ($node->getAttribute('id')==='42') {
        stream_file_assert(p5_dom_direct_text($node,'reference')==='$@NULL@$','unresolvable reference becomes a regular verified payload');
    }
}
stream_file_assert($beforeRecords[0]===$afterRecords[0] && $beforeRecords[1]===$afterRecords[1], 'ordinary file and native-resolvable alias remain semantically identical');
stream_file_assert(hash_file('sha1',$root.'/files/'.substr($hash,0,2).'/'.$hash)===$hash,'payload remains immutable');
file_put_contents($path,'<files>'.stream_file_node(43,array_replace($unresolved,['contenthash'=>str_repeat('a',40)])).'</files>');
$before = hash_file('sha256',$path);
$blocked = false;
try { p6_materialize_unresolvable_local_aliases($root); }
catch (RuntimeException $error) { $blocked = str_contains($error->getMessage(),'LOCAL_ALIAS_PAYLOAD_MISSING'); }
stream_file_assert($blocked && hash_file('sha256',$path)===$before,'missing payload blocks without rewriting source metadata');

if (in_array('--stress',$argv,true)) {
    $count = 300000;
    $file = fopen($path,'wb'); fwrite($file,'<files>');
    for ($id=1;$id<=$count;$id++) { fwrite($file,stream_file_node($id,$base)); }
    fwrite($file,'</files>'); fclose($file);
    $before = hash_file('sha256',$path);
    $bytes = filesize($path);
    $aliases = p6_materialize_unresolvable_local_aliases($root);
    $presence = p6_audit_backup_file_payload_presence($root);
    $checked = p6_validate_transportable_file_payloads($root,[['_file_id'=>$count]]);
    $items = p6_degradation_file_items($path,['files/'.substr($hash,0,2).'/'.$hash=>[]],
        'COURSE-SYNTHETIC-123456789ABC','synthetic',[],[],true);
    stream_file_assert($aliases['materialized_count']===0 && $presence['all_file_records']===$count &&
        $presence['internal_payloads_present']===$count && $checked===1 && $items===[] &&
        hash_file('sha256',$path)===$before,'large file inventories retain counts, payload checks and exact unchanged bytes');
    preg_match('/VmHWM:\s+(\d+) kB/',file_get_contents('/proc/self/status'),$match);
    $rss = (int)($match[1]??0)*1024;
    stream_file_assert($rss>0 && $rss<128*1024*1024,'native resident memory remains bounded');
    echo json_encode(['status'=>'FILE_XML_STREAM_MEMORY_OK','input_bytes'=>$bytes,
        'file_records'=>$count,'peak_resident_bytes'=>$rss,'php_peak_bytes'=>memory_get_peak_usage(true)]),PHP_EOL;
}
echo "FILE_XML_STREAM_ACCEPTANCE_OK aliases=verified native=preserved duplicates=preserved payload_failure=blocked\n";
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
foreach ($iterator as $file) { $file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname()); }
rmdir($root);

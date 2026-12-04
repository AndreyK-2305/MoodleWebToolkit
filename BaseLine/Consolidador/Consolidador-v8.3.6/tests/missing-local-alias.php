<?php
declare(strict_types=1);
define('CLI_SCRIPT',true);require '/var/www/html/config.php';
require_once '/opt/consolidator/phase5-lib.php';require_once '/opt/consolidator/phase6-lib.php';
$bytes='available source bytes';$presenthash=sha1($bytes);$absenthash=sha1('missing source bytes');
$target=['contextid'=>100,'component'=>'mod_resource','filearea'=>'content','itemid'=>0,'filepath'=>'/','filename'=>'original.pdf'];
$file=static function(int $id,string $name,string $hash,?array $reference=null,?string $repository=null):string {
    $fields=['contextid'=>100,'component'=>'mod_resource','filearea'=>'content','itemid'=>0,'filepath'=>'/','filename'=>$name,
        'contenthash'=>$hash,'filesize'=>strlen('available source bytes'),'repositorytype'=>$repository??'$@NULL@$',
        'repositoryid'=>$reference!==null?'1':'$@NULL@$','reference'=>$reference===null?'$@NULL@$':file_storage::pack_reference($reference)];
    $xml='<file id="'.$id.'">';
    foreach($fields as $key=>$value){$xml.='<'.$key.'>'.htmlspecialchars((string)$value,ENT_XML1|ENT_QUOTES).'</'.$key.'>';}
    return $xml.'</file>';
};
$ghost=array_replace($target,['contextid'=>999,'filename'=>'not-in-backup.pdf']);
$xml='<files>'.$file(1,'original.pdf',$presenthash).
    $file(2,'native-alias.pdf',$absenthash,$target,'local').
    $file(3,'broken-alias.pdf',$absenthash,$ghost,'local').
    $file(4,'materializable.pdf',$presenthash,$ghost,'local').
    $file(5,'chain.pdf',$absenthash,array_replace($target,['filename'=>'materializable.pdf']),'local').
    $file(6,'broken-chain.pdf',$absenthash,array_replace($target,['filename'=>'missing.pdf']),'local').
    $file(7,'missing.pdf',$absenthash).
    $file(8,'regular-local.pdf',$absenthash,null,'local').'</files>';
$members=['files/'.substr($presenthash,0,2).'/'.$presenthash=>['name'=>'payload','size'=>strlen($bytes)]];
$items=p6_degradation_file_items($xml,$members,'COURSE-SYNTHETIC-AAAAAAAAAAAA','synthetic',[],[]);
if(array_column($items,'file_id')!==[3,6,7,8] || array_filter($items,fn($item)=>$item['blocking'])) {
    throw new RuntimeException('Valid local aliases were omitted or missing aliases were not detected.');
}
$root=sys_get_temp_dir().'/missing-alias-probe-'.bin2hex(random_bytes(6));mkdir($root,0700);
try {
    mkdir($root.'/files/'.substr($presenthash,0,2),0700,true);file_put_contents($root.'/files/'.substr($presenthash,0,2).'/'.$presenthash,$bytes);
    file_put_contents($root.'/files.xml',$xml);
    p6_apply_degradation_plan_to_extracted_backup($root,['schema_version'=>'1.1','phase'=>'6-course-degradation-plan',
        'analyzer_version'=>'2.4','status'=>'warnings_detected','blocking_errors'=>0,'items'=>$items]);
    $materialized=p6_materialize_unresolvable_local_aliases($root);
    if($materialized['materialized_count']!==1) {throw new RuntimeException('Available alias bytes were not preserved.');}
    p6_audit_backup_file_payload_presence($root);
    $actual=[];foreach(mwt_backup_file_records($root.'/files.xml') as $node) {$actual[]=['_file_id'=>(int)$node->getAttribute('id')];}
    $verified=p6_validate_transportable_file_payloads($root,$actual,$nativeproof);
    if($verified!==2 || count($nativeproof)!==2 || $nativeproof[2]['target_contenthash']!==$presenthash ||
            $nativeproof[5]['target_contenthash']!==$presenthash) {throw new RuntimeException('Valid native aliases need terminal payload proof, not their placeholder bytes.');}
    file_put_contents($root.'/files/'.substr($presenthash,0,2).'/'.$presenthash,'corrupted');
    try {p6_validate_transportable_file_payloads($root,$actual,$nativeproof);throw new LogicException('A corrupted alias target must remain blocking');}
    catch(RuntimeException $expected) {if(!str_contains($expected->getMessage(),'NATIVE_ALIAS_TARGET_PAYLOAD_INVALID')) {throw $expected;}}
    echo "MISSING_LOCAL_ALIAS_OK resolvable=preserved available_bytes=materialized missing_bytes=warned chains=checked native_target=hash_verified corrupted_target=blocked\n";
} finally {
    $walk=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($walk as $entry){$entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($root);
}

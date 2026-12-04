<?php
declare(strict_types=1);
define('MOODLE_INTERNAL',true);$CFG=(object)['libdir'=>__DIR__.'/fixtures'];
class core_text {public static function strtolower(string $v): string {return mb_strtolower($v);}}
require_once __DIR__.'/../scripts/phase5-lib.php';require_once __DIR__.'/../scripts/phase6-lib.php';
$root=sys_get_temp_dir().'/scorm-derived-838-'.bin2hex(random_bytes(6));mkdir($root,0700);
try {
    $zip=new ZipArchive();$zip->open($root.'/package.zip',ZipArchive::CREATE);
    $zip->addFromString('imsmanifest.xml','<manifest/>');$zip->addFromString('assets/start.html','Synthetic lesson');$zip->close();
    $hash=sha1_file($root.'/package.zip');mkdir($root.'/files/'.substr($hash,0,2),0700,true);
    rename($root.'/package.zip',$root.'/files/'.substr($hash,0,2).'/'.$hash);
    file_put_contents($root.'/files.xml','<files><file id="5"><contenthash>'.$hash.'</contenthash></file></files>');
    $key='scorm|migrated-lesson';$modules=[21=>['modname'=>'scorm','module_key'=>$key]];
    $proof=p6_scorm_derived_content($root,[['_source_module_id'=>21,'_file_id'=>5,
        'component'=>'mod_scorm','filearea'=>'package']],$modules);
    if (count($proof)!==1 || count($proof[0]['members'])!==2) {throw new RuntimeException('Source package member proof incomplete');}
    $expected=['derived_scorm_content'=>$proof,'relations'=>['files'=>[]]];
    $actual=['relations'=>['files'=>[]],'scorm_content_payloads'=>[]];
    foreach ($proof[0]['members'] as $member) {
        $actual['relations']['files'][]=['activity_key'=>$key,'component'=>'mod_scorm','filearea'=>'content','filename'=>$member['filename']];
        $actual['scorm_content_payloads'][]=$member+['activity_key'=>$key,'payload_verified'=>true];
    }
    if (p5_proved_scorm_content_keys($expected,$actual)!==[$key]) {throw new RuntimeException('Exact derived population rejected');}
    foreach (['contenthash'=>str_repeat('a',40),'filepath'=>'/different/','filesize'=>999,'payload_verified'=>false] as $field=>$value) {
        $changed=$actual;$changed['scorm_content_payloads'][0][$field]=$value;
        if (p5_proved_scorm_content_keys($expected,$changed)!==[]) {throw new RuntimeException('Changed derived payload accepted: '.$field);}
    }
    $changed=$actual;$changed['relations']['files'][]=$changed['relations']['files'][0];
    if (p5_proved_scorm_content_keys($expected,$changed)!==[]) {throw new RuntimeException('Extra target file accepted');}
    $changed=$expected;$changed['relations']['files'][]=$actual['relations']['files'][0];
    if (p5_proved_scorm_content_keys($changed,$actual)!==[]) {throw new RuntimeException('Source content was discounted');}
    echo "SCORM_DERIVED_CONTENT_838_OK members=2 bytes=proved paths=proved altered_or_extra=blocked\n";
} finally {
    $walk=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($walk as $entry) {$entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($root);
}

<?php
declare(strict_types=1);
define('MOODLE_INTERNAL',true);$CFG=(object)['libdir'=>__DIR__.'/fixtures'];
class core_text {public static function strtolower(string $v):string{return mb_strtolower($v);}public static function strlen(string $v):int{return mb_strlen($v);}}
require_once __DIR__.'/../scripts/phase5-lib.php';require_once __DIR__.'/../scripts/phase6-lib.php';
$root=sys_get_temp_dir().'/applied-group-guard-'.bin2hex(random_bytes(6));mkdir($root,0700);
try {
 $key='COURSE-SISTEMAS-AAAAAAAAAAAA';$cache=$root.'/degradation-cache/'.strtolower($key);
 mkdir($cache.'/activities/assign_21',0700,true);mkdir($root.'/apply-checkpoints',0700);
 $cp=['course_key'=>$key,'source'=>'sistemas','source_course_id'=>428,'target_course_id'=>7,
     'source_backup_sha256'=>str_repeat('a',64),'degradation_plan_sha256'=>str_repeat('b',64)];
 $cppath=$root.'/apply-checkpoints/checkpoint-'.strtolower($key).'.json';file_put_contents($cppath,json_encode($cp));$cpsha=hash_file('sha256',$cppath);
 file_put_contents($cache.'/groups.xml','<groups/>');file_put_contents($cache.'/files.xml','<files/>');
 file_put_contents($cache.'/activities/assign_21/module.xml','<module id="21"/>');
 file_put_contents($cache.'/activities/assign_21/assign.xml','<activity><assign><submissions><submission id="17">'.
     '<userid>0</userid><groupid>44</groupid><attemptnumber>0</attemptnumber><status>submitted</status>'.
     '</submission></submissions></assign></activity>');
 $zip=new ZipArchive;$zip->open($root.'/source.zip',ZipArchive::CREATE);
 foreach(['groups.xml','files.xml','activities/assign_21/assign.xml'] as $relative) {$zip->addFile($cache.'/'.$relative,$relative);}$zip->close();
 try {p6_repair_applied_empty_groups($root,$cp,[],$root.'/source.zip');throw new LogicException('A submitted record must not enter the empty-draft repair');}
 catch(RuntimeException $e) {if(!str_contains($e->getMessage(),'REQUIRES_FULL_RESTORE')) {throw $e;}}
 if(hash_file('sha256',$cppath)!==$cpsha || is_dir($root.'/applied-group-repairs')) {throw new RuntimeException('A rejected repair changed protected evidence');}
 mkdir($root.'/applied-group-repairs',0700);
 file_put_contents(p6_applied_group_repair_path($root,$cp),json_encode(['original_checkpoint_sha256'=>str_repeat('c',64)]));
 try {p6_verify_applied_group_repair($root,$cp);throw new LogicException('A receipt for another checkpoint must remain invalid');}
 catch(RuntimeException $e) {if(!str_contains($e->getMessage(),'BINDING_CHANGED')) {throw $e;}}
 echo "APPLIED_GROUP_REPAIR_GUARDS_OK submitted_data=protected original_checkpoint=unchanged foreign_receipt=blocked\n";
} finally {
 $walk=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($walk as $entry){$entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($root);
}

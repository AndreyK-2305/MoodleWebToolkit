<?php
declare(strict_types=1);
define('MOODLE_INTERNAL',true);$CFG=(object)['libdir'=>__DIR__.'/fixtures'];
class core_text {public static function strtolower(string $value):string{return mb_strtolower($value);}public static function strlen(string $value):int{return mb_strlen($value);}}
require_once __DIR__.'/../scripts/phase5-lib.php';require_once __DIR__.'/../scripts/phase6-lib.php';
$root=sys_get_temp_dir().'/missing-module-probe-'.bin2hex(random_bytes(6));mkdir($root,0700);
try {
    file_put_contents($root.'/files.xml','<files/>');
    file_put_contents($root.'/moodle_backup.xml','<moodle_backup><information><contents><activities/></contents></information></moodle_backup>');
    if(p5_rewrite_backup_module_idnumbers($root,[],$emptyEvidence)!==[] || ($emptyEvidence['empty_course_verified']??false)!==true) {
        throw new RuntimeException('A genuinely empty course must remain restorable');
    }
    $xml='<moodle_backup><information><contents><activities><activity><moduleid>10</moduleid><modulename>forum</modulename></activity>'.
        '<activity><moduleid>20</moduleid><modulename>scorm</modulename></activity><activity><moduleid>21</moduleid><modulename>scorm</modulename></activity></activities></contents></information></moodle_backup>';
    file_put_contents($root.'/moodle_backup.xml',$xml);
    $inventory=['modules'=>[['source_module_id'=>10,'modname'=>'forum','instance'=>11],
        ['source_module_id'=>20,'modname'=>'scorm','instance'=>0],['source_module_id'=>21,'modname'=>'scorm','instance'=>0]],
        'counts'=>['activities'=>3],'modules_by_type'=>['forum'=>1,'scorm'=>2]];
    $original=json_encode($inventory);$key='COURSE-SISTEMAS-AAAAAAAAAAAA';$sha=str_repeat('a',64);
    $blocked=p6_missing_source_module_items($inventory,$root,$key,'sistemas',748,$sha,[]);
    if(count($blocked)!==2 || !$blocked[0]['blocking']) {throw new RuntimeException('Missing activities require explicit approval');}
    $rows=[];foreach([20,21] as $id) {$rows[]=['course_key'=>$key,'type'=>'missing_source_module','relation'=>'modules',
        'identifier'=>(string)$id,'decision'=>'accept_warning','operator'=>'synthetic-test','evidence'=>'backup_sha256='.$sha,'reason'=>'Approved empty references only'];}
    $resolutions=p6_degradation_resolution_map($rows);
    $items=p6_missing_source_module_items($inventory,$root,$key,'sistemas',748,$sha,$resolutions);
    $projected=p6_project_missing_source_modules($inventory,$items);
    if(count($projected['modules'])!==1 || $projected['counts']['activities']!==1 || isset($projected['modules_by_type']['scorm']) || json_encode($inventory)!==$original) {
        throw new RuntimeException('Only the derived inventory may omit the approved empty references');
    }
    $wrong=p6_missing_source_module_items($inventory,$root,$key,'sistemas',748,str_repeat('b',64),$resolutions);
    if(!$wrong[0]['blocking']) {throw new RuntimeException('A changed backup must invalidate the approval');}
    $applied=p6_apply_missing_source_modules($root,['items'=>$items]);$dom=new DOMDocument;$dom->load($root.'/moodle_backup.xml');
    if(count($applied)!==2 || (new DOMXPath($dom))->query('//activity')->length!==1) {throw new RuntimeException('Only the two empty declarations may be removed');}
    file_put_contents($root.'/files.xml','<files><file id="1"><component>mod_scorm</component></file></files>');
    try {p6_missing_source_module_items($inventory,$root,$key,'sistemas',748,$sha,$resolutions);throw new LogicException('Transported SCORM data must remain protected');}
    catch(RuntimeException $expected) {if(!str_contains($expected->getMessage(),'TRANSPORTED_FILE_DATA')) {throw $expected;}}
    echo "MISSING_SOURCE_MODULES_OK approval=required backup_bound=yes original_inventory=preserved transported_data=protected\n";
} finally {
    foreach(new FilesystemIterator($root) as $file) {unlink($file->getPathname());}rmdir($root);
}

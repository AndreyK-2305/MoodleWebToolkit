<?php
declare(strict_types=1);
define('MOODLE_INTERNAL',true);$CFG=(object)['libdir'=>__DIR__.'/fixtures'];
class core_text {public static function strtolower(string $v):string{return mb_strtolower($v);}public static function strlen(string $v):int{return mb_strlen($v);}}
require_once __DIR__.'/../scripts/phase5-lib.php';
require_once __DIR__.'/../scripts/ProvisionalGroups.php';
$root=sys_get_temp_dir().'/group-recovery-probe-'.bin2hex(random_bytes(6));mkdir($root,0700);
try {
    mkdir($root.'/course',0700);mkdir($root.'/activities/assign_21',0700,true);
    file_put_contents($root.'/groups.xml','<groups><group id="9"><name>Original</name><group_members><group_member><userid>7</userid></group_member></group_members></group></groups>');
    file_put_contents($root.'/course/inforef.xml','<inforef><groupref><group><id>9</id></group></groupref></inforef>');
    file_put_contents($root.'/activities/assign_21/module.xml','<module id="21"/>');
    $xml='<activity><assign><submissions><submission id="17"><userid>0</userid><groupid>44</groupid><attemptnumber>0</attemptnumber><status>submitted</status></submission></submissions></assign></activity>';
    file_put_contents($root.'/activities/assign_21/assign.xml',$xml);
    $items=p6_provisional_group_items($root,'COURSE-SISTEMAS-AAAAAAAAAAAA','sistemas',308);
    if(count($items)!==1 || $items[0]['submission_rows']!==1 || $items[0]['provisional_name']!=='Grupo pendiente SIS-308-44') {throw new RuntimeException('Group proposal incorrect');}
    $result=p6_apply_provisional_groups($root,['items'=>$items]);
    $doc=new DOMDocument;$doc->load($root.'/groups.xml');$xp=new DOMXPath($doc);
    if($result['created_groups']!==1 || $xp->query('/groups/group[@id="44"]/group_members/*')->length!==0 ||
            $xp->query('/groups/group[@id="9"]/group_members/group_member/userid')->item(0)->textContent!=='7') {throw new RuntimeException('Memberships were fabricated or original groups changed');}
    $refs=new DOMDocument;$refs->load($root.'/course/inforef.xml');
    if((new DOMXPath($refs))->query('/inforef/groupref/group/id[text()="44"]')->length!==1 ||
            file_get_contents($root.'/activities/assign_21/assign.xml')!==$xml) {throw new RuntimeException('Original submissions changed or recovery reference missing');}
    try {p6_apply_provisional_groups($root,['items'=>$items]);throw new LogicException('A group collision must remain blocking');}
    catch(RuntimeException $expected) {if(!str_contains($expected->getMessage(),'PLAN_CONFLICT')) {throw $expected;}}
    echo "PROVISIONAL_GROUPS_OK original_groups=preserved members_created=0 submissions=unchanged inforef=complete collision=blocked\n";
} finally {
    $walk=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($walk as $entry){$entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($root);
}

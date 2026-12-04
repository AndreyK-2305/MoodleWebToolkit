<?php
declare(strict_types=1);
define('MOODLE_INTERNAL', true);
$CFG=(object)['libdir'=>__DIR__.'/fixtures'];
require_once __DIR__.'/../scripts/phase5-lib.php';
require_once __DIR__.'/../scripts/phase6-lib.php';

$root=sys_get_temp_dir().'/badge-choice-'.bin2hex(random_bytes(6));
mkdir($root,0700);
try {
    $key='COURSE-SISTEMAS-AAAAAAAAAAAA';
    $sha=str_repeat('a',64);
    $definitions=fopen($root.'/badges.xml','wb');
    ftruncate($definitions,256*1024*1024); // Sparse fixture. Only the plan's size threshold is exercised here.
    fclose($definitions);
    $xml='<files><file id="1"><component>badges</component><filearea>badgeimage</filearea></file>'.
        '<file id="2"><component>mod_assign</component><filearea>intro</filearea></file>'.
        '<file id="3"><component>badges</component><filearea>other</filearea></file></files>';
    file_put_contents($root.'/files.xml',$xml);
    $pending=p6_course_badge_restore_item($root,$key,'sistemas',1,$sha,[]);
    if (($pending['blocking']??false)!==true) {throw new RuntimeException('Missing web decision must block oversized badge import');}
    $row=['course_key'=>$key,'type'=>'course_badges','relation'=>'badges','identifier'=>'',
        'operator'=>'platform-user-1','evidence'=>'backup_sha256='.$sha,'reason'=>'Synthetic web choice'];
    $preserve=p6_course_badge_restore_item($root,$key,'sistemas',1,$sha,
        p6_degradation_resolution_map([$row+['decision'=>'preserve_badges']]));
    if ($preserve['blocking']!==false || p6_omit_course_badge_payload($root,['items'=>[$preserve]])!==null ||
            file_get_contents($root.'/files.xml')!==$xml) {throw new RuntimeException('Preserve changed transported records');}
    $omit=p6_course_badge_restore_item($root,$key,'sistemas',1,$sha,
        p6_degradation_resolution_map([$row+['decision'=>'omit_badges']]));
    $result=p6_omit_course_badge_payload($root,['items'=>[$omit],'source_backup_sha256'=>$sha]);
    $ids=[];
    foreach (mwt_backup_file_records($root.'/files.xml') as $node) {$ids[]=$node->getAttribute('id');}
    if ($result['file_records_omitted']!==1 || $ids!==['2','3']) {
        throw new RuntimeException('Omission included files outside the badge image area');
    }
    try {
        p6_course_badge_restore_item($root,$key,'sistemas',1,str_repeat('b',64),
            p6_degradation_resolution_map([$row+['decision'=>'omit_badges']]));
        throw new LogicException('Stale choice was accepted');
    } catch (RuntimeException $e) {
        if ($e->getMessage()!=='COURSE_BADGES_APPROVAL_BACKUP_CHANGED') {throw $e;}
    }
    echo "COURSE_BADGE_POLICY_OK unchecked=blocked preserve=unchanged omit=badgeimage_only stale_backup=blocked\n";
} finally {
    unlink($root.'/badges.xml');unlink($root.'/files.xml');rmdir($root);
}

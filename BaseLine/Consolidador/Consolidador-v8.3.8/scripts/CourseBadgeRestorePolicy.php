<?php
declare(strict_types=1);
defined('MOODLE_INTERNAL') || die();

function p6_course_badge_restore_item(string $directory, string $coursekey, string $source,
        int $sourcecourseid, string $backupsha, array $resolutions): ?array {
    $path = $directory.'/badges.xml';
    $bytes = is_file($path) ? filesize($path) : 0;
    if ($bytes < 256 * 1024 * 1024) {return null;}
    $resolution = $resolutions[$coursekey.'|course_badges|badges|'] ?? [];
    $decision = $resolution['decision'] ?? null;
    if ($decision !== null && ($resolution['evidence']??'') !== 'backup_sha256='.$backupsha) {
        throw new RuntimeException('COURSE_BADGES_APPROVAL_BACKUP_CHANGED');
    }
    return [
        'type'=>'course_badges', 'course_key'=>$coursekey, 'source'=>$source,
        'source_course_id'=>$sourcecourseid, 'relation'=>'badges',
        'source_backup_sha256'=>$backupsha, 'definition_xml_bytes'=>$bytes,
        'decision'=>$decision, 'authorized_by'=>$resolution['operator']??null,
        'reason'=>'El curso contiene un volumen excepcional de insignias. Elija si desea conservarlas u omitir solo las insignias.',
        'blocking'=>$decision===null,
    ];
}

function p6_omit_course_badge_payload(string $directory, array $plan): ?array {
    foreach ($plan['items']??[] as $item) {
        if (($item['type']??'')!=='course_badges' || ($item['decision']??'')!=='omit_badges' ||
                ($item['blocking']??true)!==false) {continue;}
        $input = $directory.'/files.xml';
        if (filesize($directory.'/badges.xml')!==$item['definition_xml_bytes'] ||
                $item['source_backup_sha256']!==$plan['source_backup_sha256']) {
            throw new RuntimeException('COURSE_BADGES_APPROVAL_BACKUP_CHANGED');
        }
        $before = hash_file('sha256', $input);
        $result = mwt_backup_file_transform($input, static function(DOMElement $node): ?DOMElement {
            if (p5_dom_direct_text($node,'component')==='badges' &&
                    p5_dom_direct_text($node,'filearea')==='badgeimage') {return null;}
            if (p5_dom_direct_text($node,'repositorytype')==='local' &&
                    !p6_backup_nullish(p5_dom_direct_text($node,'repositoryid'))) {
                $reference=file_storage::unpack_reference((string)p5_dom_direct_text($node,'reference'));
                if (!is_array($reference) || (($reference['component']??'')==='badges' &&
                        ($reference['filearea']??'')==='badgeimage')) {
                    throw new RuntimeException('COURSE_BADGES_OMISSION_WOULD_BREAK_FILE_ALIAS');
                }
            }
            return $node;
        });
        return ['decision'=>'omit_badges','source_backup_sha256'=>$item['source_backup_sha256'],
            'definition_xml_bytes'=>$item['definition_xml_bytes'],'file_records_omitted'=>$result['records_removed'],
            'original_file_xml_sha256'=>$before,'effective_file_xml_sha256'=>hash_file('sha256',$input)];
    }
    return null;
}

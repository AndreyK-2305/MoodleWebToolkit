<?php
declare(strict_types=1);

/** A missing SCORM instance may be omitted only with exact, backup-bound approval and no transported data. */
function p6_missing_source_module_items(array $inventory,string $directory,string $coursekey,string $source,int $courseid,string $backupsha,array $resolutions):array {
    $missing=[];$seen=[];
    foreach ($inventory['modules'] ?? [] as $module) {
        $id=(int)($module['source_module_id']??0);
        if ($id<1 || isset($seen[$id])) { continue; }
        $seen[$id]=true;
        if (($module['modname']??'')!=='scorm' || (int)($module['instance']??-1)!==0) { continue; }
        if (glob(rtrim($directory,'/\\').'/activities/scorm_*')) { throw new RuntimeException('MISSING_MODULE_HAS_TRANSPORTED_ACTIVITY_DATA'); }
        foreach (mwt_backup_file_records($directory.'/files.xml') as $node) {
            if (p5_dom_direct_text($node,'component')==='mod_scorm') { throw new RuntimeException('MISSING_MODULE_HAS_TRANSPORTED_FILE_DATA'); }
        }
        $resolution=p6_degradation_find_resolution($resolutions,$coursekey,'missing_source_module','modules',(string)$id);
        $approved=$resolution!==null && ($resolution['decision']??'')==='accept_warning' &&
            ($resolution['evidence']??'')==='backup_sha256='.$backupsha;
        $missing[]=['course_key'=>$coursekey,'source'=>$source,'source_course_id'=>$courseid,'type'=>'missing_source_module',
            'classification'=>'missing_scorm_instance_without_transported_data','source_module_id'=>$id,'module_type'=>'scorm',
            'source_instance'=>0,'transported_activities'=>0,'transported_files'=>0,'relation'=>'modules',
            'reason'=>'La referencia SCORM tiene instancia 0 y el respaldo no incluye su actividad ni archivos. Requiere omisión autorizada y revisión manual.',
            'action'=>$approved?'omit_missing_module_with_warning':'block_before_restore','blocking'=>!$approved,
            'resolution'=>$resolution];
    }
    return $missing;
}

/** Project only the derived inventory; the sealed source inventory is retained byte-for-byte. */
function p6_project_missing_source_modules(array $inventory,array $items):array {
    $ids=[];
    foreach ($items as $item) {
        if (($item['type']??'')!=='missing_source_module' || ($item['action']??'')!=='omit_missing_module_with_warning' ||
                ($item['blocking']??true)!==false) { continue; }
        $id=(int)($item['source_module_id']??0);
        if ($id<1 || ($item['source_instance']??null)!==0 || ($item['module_type']??'')!=='scorm' ||
                ($item['transported_activities']??-1)!==0 || ($item['transported_files']??-1)!==0) {
            throw new RuntimeException('MISSING_MODULE_PLAN_INVALID');
        }
        $ids[$id]=true;
    }
    if (!$ids) { return $inventory; }
    $kept=[];$removed=[];
    foreach ($inventory['modules'] as $module) {
        $id=(int)($module['source_module_id']??0);
        if (!isset($ids[$id])) {$kept[]=$module;continue;}
        if (($module['modname']??'')!=='scorm' || (int)($module['instance']??-1)!==0 || isset($removed[$id])) {
            throw new RuntimeException('MISSING_MODULE_SOURCE_CHANGED');
        }
        $removed[$id]=true;
    }
    if (count($removed)!==count($ids)) { throw new RuntimeException('MISSING_MODULE_SOURCE_CHANGED'); }
    $inventory['modules']=$kept;
    $inventory['counts']['activities']=count($kept);
    $inventory['modules_by_type']['scorm']=max(0,(int)($inventory['modules_by_type']['scorm']??0)-count($removed));
    if ($inventory['modules_by_type']['scorm']===0) {unset($inventory['modules_by_type']['scorm']);}
    return $inventory;
}

function p6_apply_missing_source_modules(string $directory,array $plan):array {
    $items=array_values(array_filter($plan['items']??[],static fn($item)=>($item['type']??'')==='missing_source_module' &&
        ($item['action']??'')==='omit_missing_module_with_warning' && ($item['blocking']??true)===false));
    if (!$items) { return []; }
    if (glob(rtrim($directory,'/\\').'/activities/scorm_*')) { throw new RuntimeException('MISSING_MODULE_HAS_TRANSPORTED_ACTIVITY_DATA'); }
    foreach (mwt_backup_file_records($directory.'/files.xml') as $node) {
        if (p5_dom_direct_text($node,'component')==='mod_scorm') {throw new RuntimeException('MISSING_MODULE_HAS_TRANSPORTED_FILE_DATA');}
    }
    $ids=array_fill_keys(array_column($items,'source_module_id'),true);$path=$directory.'/moodle_backup.xml';
    $document=new DOMDocument;
    if (!$document->load($path,LIBXML_NONET)) {throw new RuntimeException('MISSING_MODULE_BACKUP_METADATA_INVALID');}
    $changed=false;
    foreach ((new DOMXPath($document))->query('//contents/activities/activity') as $node) {
        if (!isset($ids[(int)p5_dom_direct_text($node,'moduleid')])) {continue;}
        if (p5_dom_direct_text($node,'modulename')!=='scorm') {throw new RuntimeException('MISSING_MODULE_DECLARATION_CONFLICT');}
        $node->parentNode->removeChild($node);$changed=true;
    }
    if ($changed) {
        $temporary=$path.'.partial-'.bin2hex(random_bytes(5));
        if ($document->save($temporary)===false || !chmod($temporary,fileperms($path)&0777) || !rename($temporary,$path)) {
            throw new RuntimeException('MISSING_MODULE_METADATA_WRITE_FAILED');
        }
    }
    return array_map(static fn($item)=>['source_module_id'=>$item['source_module_id'],'module_type'=>'scorm',
        'source_instance'=>0,'manual_review_required'=>true,'original_backup_modified'=>false],$items);
}

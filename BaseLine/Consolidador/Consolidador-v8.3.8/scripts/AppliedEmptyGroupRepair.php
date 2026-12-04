<?php
declare(strict_types=1);

function p6_applied_group_repair_path(string $phase6,array $checkpoint):string {
    return rtrim($phase6,'/\\').'/applied-group-repairs/repair-'.p6_backup_basename($checkpoint['course_key']).'.json';
}

function p6_applied_empty_draft_metadata(array $fields): array {
    if (($fields['timestarted']??null)==='$@NULL@$') {$fields['timestarted']='0';}
    foreach (['timecreated','timemodified','timestarted','attemptnumber'] as $field) {
        if (!preg_match('/^[0-9]+$/D',$fields[$field]??'')) {
            throw new RuntimeException('APPLIED_GROUP_REPAIR_DRAFT_METADATA_INVALID');
        }
    }
    return $fields;
}

/** Repairs add only absent groups and proven empty initial drafts; applied course checkpoints stay immutable. */
function p6_repair_applied_empty_groups(string $phase6,array $checkpoint,array $inventory,string $backup):void {
    global $DB,$CFG,$USER;
    $path=p6_applied_group_repair_path($phase6,$checkpoint);
    if (is_readable($path)) {
        p6_verify_applied_group_repair($phase6,$checkpoint);
        cli_writeln('COURSE_RESTORE_WARNING course_key='.$checkpoint['course_key'].' status=reused recovered_empty_groups=1');
        return;
    }
    // New checkpoints already bind a complete restore-time group verification receipt.
    if (!empty($checkpoint['provisional_group_verification_sha256']) || ($checkpoint['normalization_policy_version']??'')==='8.3.4') {return;}
    $cache=rtrim($phase6,'/\\').'/degradation-cache/'.p6_backup_basename($checkpoint['course_key']);
    $items=p6_provisional_group_items($cache,$checkpoint['course_key'],$checkpoint['source'],(int)$checkpoint['source_course_id']);
    if (!$items) {return;}
    $cpfile=rtrim($phase6,'/\\').'/apply-checkpoints/checkpoint-'.p6_backup_basename($checkpoint['course_key']).'.json';
    $cpsha=hash_file('sha256',$cpfile);$index=p6_degradation_archive_index($backup);$metadata=[];
    $prove=static function(string $relative) use (&$metadata,$backup,$index,$cache):void {
        if (isset($metadata[$relative])) {return;}
        $sha=p6_degradation_hash_member($backup,$index,$relative);
        if (!is_readable($cache.'/'.$relative) || hash_file('sha256',$cache.'/'.$relative)!==$sha) {
            throw new RuntimeException('APPLIED_GROUP_REPAIR_SOURCE_METADATA_CHANGED');
        }
        $metadata[$relative]=$sha;
    };
    $prove('groups.xml');$prove('files.xml');$drafts=[];
    foreach ($items as $item) {
        foreach ($item['submissions'] as $source) {
            if ($source['status']!=='new' || (int)$source['attempt_number']!==0) {throw new RuntimeException('APPLIED_GROUP_REPAIR_REQUIRES_FULL_RESTORE');}
            $relative='activities/assign_'.(int)$source['source_module_id'].'/assign.xml';$prove($relative);
            $document=new DOMDocument;$document->load($cache.'/'.$relative,LIBXML_NONET);
            $matches=(new DOMXPath($document))->query('//submission[@id="'.(int)$source['submission_id'].'"]');
            if ($matches->length!==1) {throw new RuntimeException('APPLIED_GROUP_REPAIR_SUBMISSION_AMBIGUOUS');}
            $fields=[];
            foreach ($matches->item(0)->childNodes as $field) {
                if (!$field instanceof DOMElement) {continue;}
                if (in_array($field->tagName,['userid','groupid','attemptnumber','status','timecreated','timemodified','timestarted','latest'],true)) {
                    $fields[$field->tagName]=trim($field->textContent);
                } elseif (trim($field->textContent)!=='' || $field->getElementsByTagName('*')->length>0) {
                    throw new RuntimeException('APPLIED_GROUP_REPAIR_HAS_SUBMISSION_CONTENT');
                }
            }
            if (($fields['userid']??'')!=='0' || ($fields['status']??'')!=='new' || ($fields['latest']??'')!=='1' ||
                    (int)($fields['groupid']??0)!==(int)$item['group_id']) {throw new RuntimeException('APPLIED_GROUP_REPAIR_NOT_EMPTY_INITIAL_DRAFT');}
            // Older assign backups encode an unset optional start time with Moodle's NULL sentinel.
            // Required timestamps and arbitrary text must still fail validation.
            $fields=p6_applied_empty_draft_metadata($fields);
            $drafts[(int)$source['submission_id']]=['source_module_id'=>(int)$source['source_module_id'],'source_group_id'=>(int)$item['group_id'],'fields'=>$fields];
        }
    }
    foreach (mwt_backup_file_records($cache.'/files.xml') as $file) {
        if (str_starts_with((string)p5_dom_direct_text($file,'component'),'assignsubmission_') &&
                isset($drafts[(int)p5_dom_direct_text($file,'itemid')]) && p5_dom_direct_text($file,'filename')!=='.') {
            throw new RuntimeException('APPLIED_GROUP_REPAIR_HAS_ATTACHMENTS');
        }
    }
    $identity=p5_prepare_module_identities($inventory,$checkpoint['source'],(int)$checkpoint['source_course_id']);
    require_once $CFG->dirroot.'/group/lib.php';require_once $CFG->dirroot.'/mod/assign/locallib.php';
    $olduser=$USER;\core\session\manager::set_user(get_admin());
    try {
        $transaction=$DB->start_delegated_transaction();$groups=[];$records=[];
        foreach ($items as $item) {
            $group=$DB->get_record('groups',['courseid'=>$checkpoint['target_course_id'],'idnumber'=>$item['provisional_idnumber']]);
            if (!$group) {
                $id=groups_create_group((object)['courseid'=>$checkpoint['target_course_id'],'name'=>$item['provisional_name'],
                    'idnumber'=>$item['provisional_idnumber'],'description'=>'Grupo provisional: datos e integrantes originales ausentes; requiere revisión manual.',
                    'descriptionformat'=>FORMAT_HTML]);
                $group=$DB->get_record('groups',['id'=>$id],'*',MUST_EXIST);
            }
            if ($group->name!==$item['provisional_name'] || $DB->record_exists('groups_members',['groupid'=>$group->id])) {
                throw new RuntimeException('APPLIED_GROUP_REPAIR_GROUP_CHANGED');
            }
            $groups[]=['source_group_id'=>$item['group_id'],'target_group_id'=>(int)$group->id,'name'=>$group->name,
                'submission_rows'=>$item['submission_rows'],'members_created'=>0,'manual_review_required'=>true];
            foreach ($item['submissions'] as $source) {
                $draft=$drafts[(int)$source['submission_id']];$marker=$identity['modules_by_source_id'][$draft['source_module_id']]['effective_idnumber']??null;
                $cm=$DB->get_record('course_modules',['course'=>$checkpoint['target_course_id'],'idnumber'=>$marker]);
                if (!$marker || !$cm || !$DB->record_exists('modules',['id'=>$cm->module,'name'=>'assign'])) {throw new RuntimeException('APPLIED_GROUP_REPAIR_ASSIGNMENT_MAPPING_INVALID');}
                $course=$DB->get_record('course',['id'=>$checkpoint['target_course_id']],'*',MUST_EXIST);
                $assignment=new assign(context_module::instance((int)$cm->id),$cm,$course);
                $record=$assignment->get_group_submission(0,(int)$group->id,true);
                if (!$record || (int)$record->userid!==0 || $record->status!=='new' || (int)$record->attemptnumber!==0 ||
                        (int)$record->latest!==1) {throw new RuntimeException('APPLIED_GROUP_REPAIR_EXISTING_DRAFT_CHANGED');}
                $update=(object)['id'=>$record->id];
                foreach (['timecreated','timemodified','timestarted'] as $field) {$update->$field=(int)$draft['fields'][$field];}
                $DB->update_record('assign_submission',$update);
                $records[]=['source_submission_id'=>(int)$source['submission_id'],'target_submission_id'=>(int)$record->id,
                    'target_assignment_id'=>(int)$cm->instance,'target_group_id'=>(int)$group->id,
                    'fields'=>array_map(static fn($value)=>(int)$value,array_intersect_key($draft['fields'],array_flip(['timecreated','timemodified','timestarted'])))];
            }
        }
        $transaction->allow_commit();
        if (!is_dir(dirname($path)) && !mkdir(dirname($path),0770,true)) {throw new RuntimeException('APPLIED_GROUP_REPAIR_RECEIPT_UNAVAILABLE');}
        p5_write_json($path,['schema_version'=>'1.0','policy_version'=>'8.3.4','generated_at_utc'=>gmdate('c'),
            'course_key'=>$checkpoint['course_key'],'source'=>$checkpoint['source'],'source_course_id'=>$checkpoint['source_course_id'],
            'target_course_id'=>$checkpoint['target_course_id'],'original_checkpoint_sha256'=>$cpsha,
            'source_backup_sha256'=>$checkpoint['source_backup_sha256'],'degradation_plan_sha256'=>$checkpoint['degradation_plan_sha256'],
            'source_metadata_sha256'=>$metadata,'verification'=>['groups'=>$groups,'empty_drafts'=>$records,'members_created'=>0,'attachments'=>0],
            'original_checkpoint_modified'=>false,'original_backup_modified'=>false]);
        p6_verify_applied_group_repair($phase6,$checkpoint);
        cli_writeln('APPLIED_EMPTY_GROUPS_RECOVERED course_key='.$checkpoint['course_key'].' groups='.count($groups).' original_checkpoint_preserved=1');
        cli_writeln('COURSE_RESTORE_WARNING course_key='.$checkpoint['course_key'].' status=reused recovered_empty_groups='.count($groups));
    } finally {\core\session\manager::set_user($olduser);}
}

function p6_verify_applied_group_repair(string $phase6,array $checkpoint):void {
    global $DB;
    $path=p6_applied_group_repair_path($phase6,$checkpoint);if (!is_file($path)) {return;}
    if (is_link($path)) {throw new RuntimeException('APPLIED_GROUP_REPAIR_RECEIPT_UNSAFE');}
    $receipt=p5_read_json($path);$base=p6_backup_basename($checkpoint['course_key']);
    if (($receipt['original_checkpoint_sha256']??'')!==hash_file('sha256',$phase6.'/apply-checkpoints/checkpoint-'.$base.'.json') ||
            ($receipt['course_key']??'')!==$checkpoint['course_key'] || ($receipt['target_course_id']??0)!==$checkpoint['target_course_id'] ||
            ($receipt['source_backup_sha256']??'')!==$checkpoint['source_backup_sha256'] ||
            ($receipt['degradation_plan_sha256']??'')!==$checkpoint['degradation_plan_sha256']) {throw new RuntimeException('APPLIED_GROUP_REPAIR_BINDING_CHANGED');}
    if (($receipt['policy_version']??'')!=='8.3.4' || empty($receipt['verification']['groups']) ||
            empty($receipt['verification']['empty_drafts']) || ($receipt['verification']['members_created']??-1)!==0 ||
            ($receipt['verification']['attachments']??-1)!==0 || empty($receipt['source_metadata_sha256'])) {
        throw new RuntimeException('APPLIED_GROUP_REPAIR_RECEIPT_INVALID');
    }
    foreach ($receipt['source_metadata_sha256']??[] as $relative=>$sha) {
        if (!preg_match('~^(?:groups\.xml|files\.xml|activities/assign_[1-9][0-9]*/assign\.xml)$~D',$relative) ||
                hash_file('sha256',$phase6.'/degradation-cache/'.$base.'/'.$relative)!==$sha) {throw new RuntimeException('APPLIED_GROUP_REPAIR_SOURCE_CHANGED');}
    }
    foreach ($receipt['verification']['groups']??[] as $group) {
        $marker='MWT-GRP-'.substr(hash('sha256',$checkpoint['course_key'].':'.$group['source_group_id']),0,32);
        if (!$DB->record_exists('groups',['id'=>$group['target_group_id'],'courseid'=>$checkpoint['target_course_id'],'name'=>$group['name'],'idnumber'=>$marker]) ||
                $DB->record_exists('groups_members',['groupid'=>$group['target_group_id']])) {throw new RuntimeException('APPLIED_GROUP_REPAIR_GROUP_CHANGED');}
    }
    foreach ($receipt['verification']['empty_drafts']??[] as $row) {
        if (!$DB->record_exists('assign',['id'=>$row['target_assignment_id'],'course'=>$checkpoint['target_course_id']]) ||
                !$DB->record_exists('assign_submission',['id'=>$row['target_submission_id'],'assignment'=>$row['target_assignment_id'],
                    'groupid'=>$row['target_group_id'],'userid'=>0,'attemptnumber'=>0,'latest'=>1,'status'=>'new',...$row['fields']])) {
            throw new RuntimeException('APPLIED_GROUP_REPAIR_DRAFT_CHANGED');
        }
    }
}

function p6_applied_group_repair_hashes(string $phase6):array {
    $hashes=[];foreach (glob(rtrim($phase6,'/\\').'/applied-group-repairs/repair-*.json')?:[] as $path) {
        if (is_link($path)) {throw new RuntimeException('APPLIED_GROUP_REPAIR_RECEIPT_UNSAFE');}
        $receipt=p5_read_json($path);$key=$receipt['course_key']??'';
        if (!preg_match('/^COURSE-[A-Z0-9_-]+-[A-F0-9]{12}$/D',$key) ||
                $path!==p6_applied_group_repair_path($phase6,['course_key'=>$key]) ||
                !is_readable(rtrim($phase6,'/\\').'/apply-checkpoints/checkpoint-'.p6_backup_basename($key).'.json')) {
            throw new RuntimeException('APPLIED_GROUP_REPAIR_FOREIGN_RECEIPT');
        }
        $hashes[basename($path)]=hash_file('sha256',$path);
    }ksort($hashes,SORT_STRING);return $hashes;
}

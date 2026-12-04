<?php
declare(strict_types=1);

/** Explicit measurement policy. The normal academic acceptance path remains strict. */
function p6_benchmark_validate_policy(array $policy,string $configsha,string $manifestsha,string $targetid,string $targeturl):void {
    if (($policy['schema_version']??null)!=='1.0' || ($policy['purpose']??null)!=='measurement_with_incomplete_content' ||
            ($policy['allow_incomplete_content']??null)!==true || ($policy['allow_all_course_failures']??null)!==true ||
            ($policy['academic_integrity_certified']??null)!==false ||
            !preg_match('/^[a-f0-9-]{36}$/D',(string)($policy['execution_uuid']??'')) ||
            !is_string($policy['operator']??null) || trim($policy['operator'])==='' || empty($policy['approved_at_utc']) ||
            ($policy['config_sha256']??null)!==$configsha || ($policy['manifest_sha256']??null)!==$manifestsha ||
            ($policy['target_id']??null)!==$targetid || rtrim((string)($policy['target_url']??''),'/')!==rtrim($targeturl,'/')) {
        throw new RuntimeException('BENCHMARK_POLICY_NOT_EXPLICIT_OR_SCOPE_CHANGED');
    }
}

function p6_benchmark_policy(string $phase6,string $configsha,string $targetid):?array {
    global $CFG;
    $path=rtrim($phase6,'/\\').'/benchmark-policy.json';
    if (!file_exists($path)) {return null;}
    if (is_link($path) || !is_readable($path) || filesize($path)>65536) {throw new RuntimeException('BENCHMARK_POLICY_UNSAFE');}
    $policy=p5_read_json($path);
    p6_benchmark_validate_policy($policy,$configsha,hash_file('sha256',$phase6.'/batch_manifest.json'),$targetid,$CFG->wwwroot);
    $policy['_sha256']=hash_file('sha256',$path);return $policy;
}

function p6_benchmark_assert_completed_attempt(array $workers,int $expected):void {
    if (($workers['active']??null)!==[] || (int)($workers['pending']??-1)!==0 ||
            (int)($workers['total']??-1)!==$expected ||
            (int)($workers['completed']??-1)+(int)($workers['failed']??-1)!==$expected) {
        throw new RuntimeException('BENCHMARK_ATTEMPT_NOT_FINISHED');
    }
}

/** True applied checkpoints are retained byte-for-byte; exceptions use separate receipts. */
function p6_benchmark_checkpoint_evidence(string $phase6,array $plan,string $manifestsha):array {
    $base=p6_backup_basename($plan['course_key']);$path=$phase6.'/apply-checkpoints/checkpoint-'.$base.'.json';
    if (!is_readable($path) || is_link($path)) {return ['verified'=>false,'checkpoint'=>null,'error'=>'APPLIED_CHECKPOINT_ABSENT'];}
    $cp=p5_read_json($path);
    if (($cp['checkpoint_status']??null)!=='applied' || ($cp['course_key']??null)!==$plan['course_key'] ||
            ($cp['manifest_sha256']??null)!==$manifestsha) {return ['verified'=>false,'checkpoint'=>$cp,'error'=>'APPLIED_CHECKPOINT_BINDING_FAILED'];}
    foreach (['normalization_audit_sha256'=>'normalization-audits/audit-',
              'target_inventory_sha256'=>'target-inventories/inventory-',
              'effective_source_inventory_sha256'=>'effective-source-inventories/inventory-',
              'degradation_plan_sha256'=>'course-degradation-plans/plan-'] as $field=>$prefix) {
        $file=$phase6.'/'.$prefix.$base.'.json';
        if (!is_readable($file) || is_link($file) || hash_file('sha256',$file)!==($cp[$field]??null)) {
            return ['verified'=>false,'checkpoint'=>$cp,'error'=>'APPLIED_CHECKPOINT_EVIDENCE_CHANGED'];
        }
    }
    try {p6_verify_group_recovery_receipt($phase6,$cp);} catch (Throwable $error) {
        return ['verified'=>false,'checkpoint'=>$cp,'error'=>'GROUP_RECOVERY_REQUIRES_REVIEW'];
    }
    return ['verified'=>true,'checkpoint'=>$cp,'sha256'=>hash_file('sha256',$path),'error'=>null];
}

function p6_benchmark_adopt(array $bundle,string $phase6,array $policy,array $workers,string $workerssha):array {
    global $DB;
    $plans=$bundle['restore_courses'];p6_benchmark_assert_completed_attempt($workers,count($plans));
    $rows=[];$exceptions=[];$verified=0;$represented=0;$omitted=0;$warnings=0;$enrolments=0;$roles=0;$targets=[];
    $directory=$phase6.'/benchmark-exceptions';if (!is_dir($directory) && !mkdir($directory,0770,true)) {throw new RuntimeException('BENCHMARK_RECEIPTS_UNAVAILABLE');}
    foreach ($plans as $plan) {
        $key=$plan['course_key'];$base=p6_backup_basename($key);
        $statepath=$phase6.'/course-worker-states/state-'.$base.'.json';$worker=p5_read_json($statepath);
        if (($worker['course_key']??null)!==$key || !in_array($worker['status']??null,['SUCCESS','WARNING','WAITING_MANUAL','FATAL_SYSTEMIC'],true)) {
            throw new RuntimeException('BENCHMARK_COURSE_ATTEMPT_NOT_TERMINAL');
        }
        $proof=p6_benchmark_checkpoint_evidence($phase6,$plan,$bundle['manifest_sha256']);$cp=$proof['checkpoint'];
        if ($proof['verified'] && ($cp['source_backup_sha256']??null)!==($bundle['manifest_entries_by_course'][$key]['source_backup_sha256']??null)) {
            $proof['verified']=false;$proof['error']='APPLIED_SOURCE_BACKUP_BINDING_CHANGED';
        }
        $diagpath=$phase6.'/restore-diagnostics/diagnostic-'.$base.'.json';$diag=is_readable($diagpath)?p5_read_json($diagpath):[];
        $statefile=$phase6.'/apply-states/state-'.$base.'.json';$state=is_readable($statefile)?p5_read_json($statefile):[];
        $courseid=(int)($cp['target_course_id']??$state['target_course_id']??$diag['target_course_id']??0);
        $course=$courseid>0?$DB->get_record('course',['id'=>$courseid],'id,category,fullname,shortname,idnumber'):false;
        $good=$proof['verified'] && in_array($worker['status'],['SUCCESS','WARNING'],true) && $course &&
            (string)$course->idnumber===(string)$plan['target_course_marker'];
        if ($course && isset($targets[$courseid])) {throw new RuntimeException('BENCHMARK_TARGET_COURSE_COLLISION');}
        if ($course) {$targets[$courseid]=true;$represented++;} else {$courseid=0;$omitted++;}
        $receiptsha='';$accepted=$good?'verified_checkpoint':($course?'imported_with_incidents':'omitted_with_incidents');
        if ($good) {$verified++;$count=(int)($cp['degradation_warning_count']??0);}
        else {
            $entry=$bundle['manifest_entries_by_course'][$key];
            $receipt=['schema_version'=>'1.0','purpose'=>$policy['purpose'],'academic_integrity_certified'=>false,
                'generated_at_utc'=>gmdate('c'),'policy_sha256'=>$policy['_sha256'],'manifest_sha256'=>$bundle['manifest_sha256'],
                'course_key'=>$key,'source'=>$plan['source'],'source_course_id'=>(int)$plan['source_course_id'],
                'source_backup_sha256'=>$entry['source_backup_sha256'],'target_course_id'=>$courseid?:null,'acceptance'=>$accepted,
                'worker_status'=>$worker['status'],'failure_stage'=>$diag['stage']??null,'error_class'=>$diag['error_class']??null,
                'reason_code'=>$proof['error']??'ACADEMIC_IMPORT_INCOMPLETE','worker_state_sha256'=>hash_file('sha256',$statepath),
                'restore_diagnostic_sha256'=>is_readable($diagpath)?hash_file('sha256',$diagpath):null,
                'original_checkpoint_sha256'=>is_readable($phase6.'/apply-checkpoints/checkpoint-'.$base.'.json')?hash_file('sha256',$phase6.'/apply-checkpoints/checkpoint-'.$base.'.json'):null,
                'original_checkpoint_modified'=>false,'original_backup_modified'=>false,'moodle_modified'=>false];
            $receiptpath=$directory.'/exception-'.$base.'.json';p5_write_json($receiptpath,$receipt);$receiptsha=hash_file('sha256',$receiptpath);
            $exceptions[basename($receiptpath)]=$receiptsha;$count=max(1,(int)($cp['degradation_warning_count']??0));
        }
        $effectiveenrolments=$good?(int)($cp['effective_enrolments']??0):0;$effectiveroles=$good?(int)($cp['effective_roles']??0):0;
        $rows[]=['course_key'=>$key,'source'=>$plan['source'],'source_course_id'=>(int)$plan['source_course_id'],
            'target_course_id'=>$courseid?:'','target_category_id'=>$course?(int)$course->category:'',
            'target_course_marker'=>$course?(string)$course->idnumber:'','target_shortname'=>$course?(string)$course->shortname:$plan['target_shortname'],
            'target_fullname'=>$course?(string)$course->fullname:$plan['target_fullname'],'effective_enrolments'=>$effectiveenrolments,'effective_roles'=>$effectiveroles,
            'checkpoint_sha256'=>$good?$proof['sha256']:'','warning_items'=>$count,
            'apply_status'=>$good?($count?'completed_with_warnings':'completed'):$accepted,
            'benchmark_acceptance'=>$accepted,'benchmark_receipt_sha256'=>$receiptsha];
        $warnings+=$count;$enrolments+=$effectiveenrolments;$roles+=$effectiveroles;
    }
    ksort($exceptions,SORT_STRING);
    p5_write_csv($phase6.'/course_map.csv',array_keys($rows[0]),$rows);
    $acceptance=['schema_version'=>'1.0','purpose'=>$policy['purpose'],'academic_integrity_certified'=>false,
        'policy_sha256'=>$policy['_sha256'],'config_sha256'=>$policy['config_sha256'],'manifest_sha256'=>$bundle['manifest_sha256'],
        'worker_status_sha256'=>$workerssha,'generated_at_utc'=>gmdate('c'),'exception_receipts_sha256'=>$exceptions,
        'courses_expected'=>count($plans),'courses_processed'=>count($rows),'courses_verified'=>$verified,
        'courses_incomplete'=>count($rows)-$verified,'courses_represented'=>$represented,'courses_omitted'=>$omitted,
        'course_map_sha256'=>hash_file('sha256',$phase6.'/course_map.csv'),'warning_items'=>$warnings,'courses'=>$rows];
    p5_write_json($phase6.'/benchmark-acceptance.json',$acceptance);
    $summary=['schema_version'=>'1.0','phase'=>'6-benchmark-acceptance','generated_at_utc'=>gmdate('c'),
        'config_sha256'=>$policy['config_sha256'],'target_id'=>$policy['target_id'],'batch_id'=>$bundle['summary']['batch_id'],
        'manifest_sha256'=>$bundle['manifest_sha256'],'benchmark_policy_sha256'=>$policy['_sha256'],
        'benchmark_acceptance_sha256'=>hash_file('sha256',$phase6.'/benchmark-acceptance.json'),
        'course_map_sha256'=>$acceptance['course_map_sha256'],'apply_status'=>'benchmark_imported_with_incidents',
        'academic_integrity_certified'=>false,'courses_expected'=>count($plans),'courses_processed'=>count($rows),
        'courses_applied'=>$represented,'courses_verified'=>$verified,'courses_incomplete'=>count($rows)-$verified,
        'courses_omitted'=>$omitted,'courses_pending'=>0,'courses_with_warnings'=>count(array_filter($rows,static fn($r)=>$r['warning_items']>0)),
        'warning_items'=>$warnings,'effective_enrolments'=>$enrolments,'effective_roles'=>$roles,
        'enrolment_role_counts_scope'=>'verified_courses_only','destination_write_performed'=>true,'benchmark'=>true];
    p5_write_json($phase6.'/batch_apply_summary.json',$summary);return $summary;
}

/** Reuse sealed checkpoints, and the already attempted failures explicitly accepted for this measurement. */
function p6_benchmark_seed(array $bundle,string $phase6,array $policy):array {
    global $DB;
    if (($policy['reuse_verified_checkpoints']??null)!==true ||
            strtotime((string)($policy['accept_existing_failures_since_utc']??''))===false) {
        throw new RuntimeException('BENCHMARK_RESUME_SCOPE_REQUIRED');
    }
    $since=strtotime($policy['accept_existing_failures_since_utc']);$reused=[];$pending=[];$warnings=0;
    foreach ($bundle['restore_courses'] as $plan) {
        $key=$plan['course_key'];$base=p6_backup_basename($key);$path=$phase6.'/course-worker-states/state-'.$base.'.json';
        $worker=is_readable($path)?p5_read_json($path):[];
        $proof=p6_benchmark_checkpoint_evidence($phase6,$plan,$bundle['manifest_sha256']);$cp=$proof['checkpoint'];
        if ($proof['verified'] && ($cp['source_backup_sha256']??null)!==($bundle['manifest_entries_by_course'][$key]['source_backup_sha256']??null)) {$proof['verified']=false;}
        $course=$cp&&!empty($cp['target_course_id'])?$DB->get_record('course',['id'=>(int)$cp['target_course_id']],'id,idnumber'):false;
        $existingfailure=in_array($worker['status']??null,['WAITING_MANUAL','FATAL_SYSTEMIC'],true) &&
            strtotime((string)($worker['updated_at_utc']??''))!==false && strtotime($worker['updated_at_utc'])>=$since;
        $checkpointusable=$proof['verified'] && $course && (string)$course->idnumber===(string)$plan['target_course_marker'] &&
            in_array($worker['status']??null,['SUCCESS','WARNING'],true);
        if (!$checkpointusable && !$existingfailure) {$pending[]=$key;continue;}
        $reused[$key]=['acceptance'=>$checkpointusable?'verified_checkpoint':'existing_failure_accepted_for_measurement',
            'checkpoint_sha256'=>$checkpointusable?$proof['sha256']:null,'worker_state_sha256'=>hash_file('sha256',$path)];
        $warnings+=(!$checkpointusable || ($cp['degradation_warning_count']??0)>0 || ($worker['status']??'')==='WARNING')?1:0;
    }
    $result=['schema_version'=>'1.0','generated_at_utc'=>gmdate('c'),'config_sha256'=>$policy['config_sha256'],
        'manifest_sha256'=>$bundle['manifest_sha256'],'benchmark_policy_sha256'=>$policy['_sha256'],
        'academic_integrity_certified'=>false,'reused_courses'=>$reused,'pending_course_keys'=>$pending,
        'completed_seed'=>count($reused),'warning_seed'=>$warnings,'courses_expected'=>count($bundle['restore_courses'])];
    p5_write_json($phase6.'/benchmark-resume.json',$result);return $result;
}

function p6_benchmark_verify_snapshot(string $phase6,array $policy):array {
    $summary=p5_read_json($phase6.'/batch_apply_summary.json');$path=$phase6.'/benchmark-acceptance.json';
    if (($summary['apply_status']??null)!=='benchmark_imported_with_incidents' || ($summary['academic_integrity_certified']??null)!==false ||
            ($summary['config_sha256']??null)!==$policy['config_sha256'] || ($summary['target_id']??null)!==$policy['target_id'] ||
            ($summary['manifest_sha256']??null)!==$policy['manifest_sha256'] ||
            ($summary['benchmark_policy_sha256']??null)!==$policy['_sha256'] ||
            ($summary['benchmark_acceptance_sha256']??null)!==hash_file('sha256',$path) ||
            ($summary['course_map_sha256']??null)!==hash_file('sha256',$phase6.'/course_map.csv')) {throw new RuntimeException('BENCHMARK_ACCEPTANCE_BINDING_CHANGED');}
    $acceptance=p5_read_json($path);
    if (($acceptance['policy_sha256']??null)!==$policy['_sha256'] || ($acceptance['manifest_sha256']??null)!==$policy['manifest_sha256'] ||
            ($acceptance['academic_integrity_certified']??null)!==false) {throw new RuntimeException('BENCHMARK_ACCEPTANCE_SCOPE_CHANGED');}
    foreach ($acceptance['exception_receipts_sha256'] as $name=>$sha) {
        if (!preg_match('/^exception-course-[a-z0-9_-]+-[a-f0-9]{12}\.json$/D',$name) ||
                hash_file('sha256',$phase6.'/benchmark-exceptions/'.$name)!==$sha) {throw new RuntimeException('BENCHMARK_EXCEPTION_RECEIPT_CHANGED');}
    }
    foreach ($acceptance['courses'] as $row) {
        if ($row['benchmark_acceptance']!=='verified_checkpoint') {continue;}
        $path=$phase6.'/apply-checkpoints/checkpoint-'.p6_backup_basename($row['course_key']).'.json';
        if (hash_file('sha256',$path)!==$row['checkpoint_sha256']) {throw new RuntimeException('BENCHMARK_ORIGINAL_CHECKPOINT_CHANGED');}
    }
    return $summary;
}

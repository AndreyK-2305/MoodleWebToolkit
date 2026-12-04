<?php
declare(strict_types=1);
function p5_read_json(string $path):array{return json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);}
function p5_write_json(string $path,array $value):void{file_put_contents($path,json_encode($value));}
function p5_write_csv(string $path,array $fields,array $rows):void{$h=fopen($path,'w');fputcsv($h,$fields,',','"','');foreach($rows as $row){fputcsv($h,array_values($row),',','"','');}fclose($h);}
function p6_backup_basename(string $key):string{return strtolower($key);}
function p6_verify_group_recovery_receipt(string $phase,array $cp):void{}
require dirname(__DIR__).'/scripts/BenchmarkExceptions.php';
function check(bool $ok,string $message):void{if(!$ok){throw new RuntimeException($message);}}
function blocked(callable $action,string $fragment):void{try{$action();}catch(RuntimeException $e){check(str_contains($e->getMessage(),$fragment),'Wrong guard');return;}throw new RuntimeException('Guard did not reject '.$fragment);}
$root=sys_get_temp_dir().'/mwt-benchmark-fixture-'.bin2hex(random_bytes(6));mkdir($root,0700);
foreach(['apply-checkpoints','normalization-audits','target-inventories','effective-source-inventories','course-degradation-plans','course-worker-states','restore-diagnostics','apply-states'] as $dir){mkdir($root.'/'.$dir);}
$CFG=(object)['wwwroot'=>'https://test.example.invalid'];$config=str_repeat('a',64);$manifest=str_repeat('b',64);
$policy=['schema_version'=>'1.0','purpose'=>'measurement_with_incomplete_content','allow_incomplete_content'=>true,
 'allow_all_course_failures'=>true,'academic_integrity_certified'=>false,'execution_uuid'=>'83e510f9-4690-4d8c-8cbf-d3caf60ddd86',
 'operator'=>'Test administrator','approved_at_utc'=>'2026-11-26T12:00:00Z','config_sha256'=>$config,'manifest_sha256'=>$manifest,
 'target_id'=>'target','target_url'=>$CFG->wwwroot,'_sha256'=>str_repeat('c',64)];
try {
 check(p6_benchmark_policy($root,$config,'target')===null,'Normal path must stay strict without explicit policy');
 p6_benchmark_validate_policy($policy,$config,$manifest,'target',$CFG->wwwroot);
 foreach(['allow_incomplete_content'=>'yes','academic_integrity_certified'=>true,'operator'=>'','manifest_sha256'=>str_repeat('0',64)] as $field=>$value){
  $bad=$policy;$bad[$field]=$value;blocked(fn()=>p6_benchmark_validate_policy($bad,$config,$manifest,'target',$CFG->wwwroot),'POLICY');
 }
 $workers=['active'=>[],'pending'=>0,'total'=>3,'completed'=>1,'failed'=>2];
 p6_benchmark_assert_completed_attempt($workers,3);
 $bad=$workers;$bad['active']=[['worker'=>1]];blocked(fn()=>p6_benchmark_assert_completed_attempt($bad,3),'NOT_FINISHED');
 $bad=$workers;$bad['pending']=1;blocked(fn()=>p6_benchmark_assert_completed_attempt($bad,3),'NOT_FINISHED');
 $plans=[];$entries=[];
 foreach([1,2,3] as $i){
  $key='COURSE-SRC-'.str_pad((string)$i,12,'0',STR_PAD_LEFT);$base=strtolower($key);
  $plans[]=['course_key'=>$key,'source'=>'src','source_course_id'=>$i,'target_course_marker'=>'marker-'.$i,'target_shortname'=>'course-'.$i,'target_fullname'=>'Course '.$i];
  $entries[$key]=['source_backup_sha256'=>str_repeat((string)$i,64)];
  p5_write_json($root.'/course-worker-states/state-'.$base.'.json',['course_key'=>$key,'status'=>$i===1?'SUCCESS':'WAITING_MANUAL']);
  if($i>1){p5_write_json($root.'/restore-diagnostics/diagnostic-'.$base.'.json',['course_key'=>$key,'target_course_id'=>$i===2?12:0,'stage'=>'verify_inventory','error_class'=>'RuntimeException']);}
 }
 $key=$plans[0]['course_key'];$base=strtolower($key);$cp=['checkpoint_status'=>'applied','course_key'=>$key,'manifest_sha256'=>$manifest,'target_course_id'=>11,'source_backup_sha256'=>str_repeat('1',64),
  'degradation_warning_count'=>0,'effective_enrolments'=>4,'effective_roles'=>4];
 foreach(['normalization_audit_sha256'=>'normalization-audits/audit-','target_inventory_sha256'=>'target-inventories/inventory-',
  'effective_source_inventory_sha256'=>'effective-source-inventories/inventory-','degradation_plan_sha256'=>'course-degradation-plans/plan-'] as $field=>$prefix){
  $path=$root.'/'.$prefix.$base.'.json';p5_write_json($path,['test'=>'sealed metadata']);$cp[$field]=hash_file('sha256',$path);
 }
 $cppath=$root.'/apply-checkpoints/checkpoint-'.$base.'.json';p5_write_json($cppath,$cp);$before=file_get_contents($cppath);
 $DB=new class {function get_record($table,$where,$fields){$id=$where['id'];return in_array($id,[11,12],true)?(object)['id'=>$id,'category'=>1,'fullname'=>'Course '.($id-10),'shortname'=>'course-'.($id-10),'idnumber'=>$id===11?'marker-1':'']:false;}};
 $bundle=['restore_courses'=>$plans,'manifest_sha256'=>$manifest,'manifest_entries_by_course'=>$entries,'summary'=>['batch_id'=>'fixture-batch']];
 $policy['reuse_verified_checkpoints']=true;$policy['accept_existing_failures_since_utc']='2026-11-26T12:00:00Z';
 $recent=$root.'/course-worker-states/state-'.strtolower($plans[1]['course_key']).'.json';
 p5_write_json($recent,['course_key'=>$plans[1]['course_key'],'status'=>'WAITING_MANUAL','updated_at_utc'=>'2026-11-26T12:01:00Z']);
 $seed=p6_benchmark_seed($bundle,$root,$policy);
 check($seed['completed_seed']===2 && $seed['pending_course_keys']===[$plans[2]['course_key']],'Only sealed successes and the scoped recent failure may be reused');
 check(file_get_contents($cppath)===$before,'Seeding changed a real checkpoint');
 $summary=p6_benchmark_adopt($bundle,$root,$policy,$workers,str_repeat('d',64));
 check($summary['courses_processed']===3 && $summary['courses_verified']===1,'Incomplete courses must not be reported as verified');
 check($summary['courses_incomplete']===2 && $summary['courses_applied']===2 && $summary['courses_omitted']===1,'Partial and omitted courses must remain distinct');
 check($summary['academic_integrity_certified']===false,'Benchmark must never certify full academic integrity');
 check(file_get_contents($cppath)===$before,'Original applied checkpoint changed');
 check(count(glob($root.'/apply-checkpoints/*.json'))===1,'A fake successful checkpoint was created');
 p6_benchmark_verify_snapshot($root,$policy);
 $receipt=glob($root.'/benchmark-exceptions/*.json')[0];file_put_contents($receipt,'{}');
 blocked(fn()=>p6_benchmark_verify_snapshot($root,$policy),'RECEIPT_CHANGED');
 echo "BENCHMARK_EXCEPTIONS_OK explicit_policy=required normal_path=strict incomplete=not_verified original_checkpoints=unchanged fake_success_checkpoints=0 receipt_changes=blocked\n";
} finally {
 $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($iterator as $entry){$entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($root);
}

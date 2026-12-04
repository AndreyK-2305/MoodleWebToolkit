<?php
declare(strict_types=1);
define('CLI_SCRIPT',true);
require '/var/www/html/config.php';require_once $CFG->libdir.'/clilib.php';
require_once '/opt/consolidator/phase5-lib.php';require_once '/opt/consolidator/phase6-lib.php';
require_once '/opt/consolidator/BenchmarkExceptions.php';
[$options,$unknown]=cli_get_params(['phase4'=>'/exports/phase4','phase6'=>'/exports/phase6','configsha'=>null,
    'targetid'=>null,'expectlab'=>0,'verify'=>0,'seed'=>0],[]);
if($unknown){cli_error('BENCHMARK_UNKNOWN_ARGUMENTS');}
try {
    $phase6=rtrim((string)$options['phase6'],'/\\');$configsha=p5_require_sha256((string)$options['configsha'],'configsha');
    $targetid=p5_norm((string)$options['targetid']);$policy=p6_benchmark_policy($phase6,$configsha,$targetid);
    if(!$policy){throw new RuntimeException('BENCHMARK_POLICY_REQUIRED');}
    $bundle=p6_load_reference_manifest((string)$options['phase4'],$phase6,$configsha,$targetid,(bool)(int)$options['expectlab']);
    if((int)$options['seed']===1) {
        $seed=p6_benchmark_seed($bundle,$phase6,$policy);
        cli_writeln('BENCHMARK_RESUME_READY reused='.$seed['completed_seed'].' pending='.count($seed['pending_course_keys']));
    } elseif((int)$options['verify']===1) {
        $apply=p6_benchmark_verify_snapshot($phase6,$policy);$acceptance=p5_read_json($phase6.'/benchmark-acceptance.json');
        $rows=array_map(static fn($row)=>['course_key'=>$row['course_key'],'source'=>$row['source'],
            'source_course_id'=>$row['source_course_id'],'target_course_id'=>$row['target_course_id'],
            'validation'=>$row['benchmark_acceptance']==='verified_checkpoint'?'passed':'accepted_incomplete_for_measurement',
            'issues'=>$row['benchmark_acceptance']==='verified_checkpoint'?'':'Contenido incompleto aceptado por el operador exclusivamente para medir esta pasada.'],$acceptance['courses']);
        p5_write_csv($phase6.'/batch_verification.csv',array_keys($rows[0]),$rows);
        $pilot=p5_read_json($phase6.'/target_inventory.json')['approved_phase5_pilot']??[];
        $pilotcourse=$DB->get_record('course',['id'=>(int)($pilot['target_course_id']??0)],'id,idnumber',MUST_EXIST);
        if($pilotcourse->idnumber!==($pilot['target_course_marker']??null)){throw new RuntimeException('BENCHMARK_PILOT_CHANGED');}
        $summary=['schema_version'=>'1.0','phase'=>'6-benchmark-verification','generated_at_utc'=>gmdate('c'),
            'config_sha256'=>$configsha,'target_id'=>$targetid,'manifest_sha256'=>$bundle['manifest_sha256'],
            'batch_id'=>$bundle['summary']['batch_id'],'benchmark'=>true,'academic_integrity_certified'=>false,
            'benchmark_policy_sha256'=>$policy['_sha256'],'benchmark_acceptance_sha256'=>hash_file('sha256',$phase6.'/benchmark-acceptance.json'),
            'batch_apply_summary_sha256'=>hash_file('sha256',$phase6.'/batch_apply_summary.json'),
            'course_map_sha256'=>hash_file('sha256',$phase6.'/course_map.csv'),
            'verification_csv_sha256'=>hash_file('sha256',$phase6.'/batch_verification.csv'),
            'courses_expected'=>$apply['courses_expected'],'courses_processed'=>$apply['courses_processed'],
            'courses_verified'=>$apply['courses_verified'],'courses_incomplete'=>$apply['courses_incomplete'],
            'courses_omitted'=>$apply['courses_omitted'],'failed_courses'=>$apply['courses_incomplete'],
            'pilot_course_id'=>(int)$pilotcourse->id,'pilot_preserved'=>true,
            'validation'=>'accepted_for_measurement_with_incidents','verification_mode'=>'sealed_evidence_with_explicit_academic_exceptions'];
        p5_write_json($phase6.'/batch_verification.json',$summary);
        cli_writeln('BENCHMARK_VERIFY_ACCEPTED verified='.$summary['courses_verified'].' incomplete='.$summary['courses_incomplete'].' academic_integrity_certified=0');
    } else {
        $path=$phase6.'/benchmark-worker-status.json';$workers=p5_read_json($path);
        $summary=p6_benchmark_adopt($bundle,$phase6,$policy,$workers,hash_file('sha256',$path));
        cli_writeln('BENCHMARK_BATCH_ACCEPTED processed='.$summary['courses_processed'].' verified='.$summary['courses_verified'].' incomplete='.$summary['courses_incomplete'].' omitted='.$summary['courses_omitted']);
    }
} catch(Throwable $error){cli_error('BENCHMARK_ERROR '.$error->getMessage());}

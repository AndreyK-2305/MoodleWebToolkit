<?php
declare(strict_types=1);
define('MOODLE_INTERNAL',true);
$CFG=(object)['libdir'=>__DIR__.'/fixtures'];
require_once __DIR__.'/../scripts/phase5-lib.php';
require_once __DIR__.'/../scripts/phase6-lib.php';
$sha=str_repeat('a',64);
$candidates=[
    ['_source_module_id'=>8,'attempt_id'=>11,'preview'=>0,'_question_usage_missing'=>true],
    ['_source_module_id'=>8,'attempt_id'=>12,'preview'=>0,'_question_usage_missing'=>false],
    ['_source_module_id'=>8,'attempt_id'=>13,'preview'=>1,'_question_usage_missing'=>true],
];
$ids=p6_incomplete_quiz_attempt_ids($candidates);
$plan=['source_backup_sha256'=>$sha,'items'=>[
    ['type'=>'incomplete_quiz_attempts','decision'=>'omit_incomplete_quiz_attempts',
        'source_backup_sha256'=>$sha,'blocking'=>false,'attempt_count'=>1,'attempts_sha256'=>p6_value_sha256($ids)],
]];
if ($ids!==['8:11'] || p6_quiz_candidates_after_review($candidates,null)!==$candidates ||
        p6_quiz_candidates_after_review($candidates,$plan)!==[$candidates[1],$candidates[2]]) {
    throw new RuntimeException('The verified decision must omit only the explicitly identified incomplete academic attempt');
}
foreach (['blocking'=>true,'attempt_count'=>2,'attempts_sha256'=>str_repeat('b',64),'source_backup_sha256'=>str_repeat('c',64)] as $field=>$value) {
    $mismatch=$plan;$mismatch['items'][0][$field]=$value;
    try {
        p6_quiz_candidates_after_review($candidates,$mismatch);
        throw new LogicException('Changed evidence was accepted: '.$field);
    } catch (RuntimeException $e) {
        if ($e->getMessage()!=='QUIZ_ATTEMPT_OMISSION_EVIDENCE_CHANGED') {throw $e;}
    }
}
echo "INCOMPLETE_QUIZ_REVIEW_OK exact_attempt=omitted_after_authorization intact_attempts=retained altered_evidence=blocked\n";

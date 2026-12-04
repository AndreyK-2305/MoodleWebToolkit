<?php
declare(strict_types=1);
require __DIR__ . '/v8-rc5-quiz-attempts.php';
$modules = [101 => ['module_key'=>'quiz|a','modname'=>'quiz'],102=>['module_key'=>'quiz|b','modname'=>'quiz']];
$legacy = static fn(int $user): array => ['source_user_id'=>$user,'activity_key'=>'quiz|evaluación','state'=>'finished','sumgrades'=>8.25];
$aliases = ['quiz|evaluación'=>[101,102]];
$evidence = rc5qa_evidence();
$result = p6_quiz_attempt_legacy_projection([$legacy(7),$legacy(7)],
    [rc5qa_candidate(7,101),rc5qa_candidate(7,102)],$modules,$aliases,$aliases,$evidence);
rc5qa_check(count($result)===2 && array_column($result,'activity_key')===['quiz|a','quiz|b'],
    'Two equally named quizzes must retain both transported attempts.');
rc5qa_check($evidence['quiz_attempt_projection']['transported_attempts_covered_without_reusing_inventory_rows']===true,
    'The transport capacity proof must be recorded.');
rc5qa_block(static function() use ($legacy,$modules,$aliases): void {
    $evidence=rc5qa_evidence();
    p6_quiz_attempt_legacy_projection([$legacy(7)],
        [rc5qa_candidate(7,101),rc5qa_candidate(7,102)],$modules,$aliases,$aliases,$evidence);
},'QUIZ_ATTEMPT_TRANSPORT_UNEXPLAINED');
$evidence=rc5qa_evidence();
$orphan=['source_user_id'=>7,'activity_key'=>'quiz|actividad antigua ausente','state'=>'inprogress','sumgrades'=>null];
$result=p6_quiz_attempt_legacy_projection([$orphan],[],$modules,[],[],$evidence);
rc5qa_check($result===[] && $evidence['quiz_attempt_projection']['excluded_legacy_rows']===1,
    'A legacy orphan absent from the MBZ must use the inherited transport projection.');
rc5qa_block(static function() use ($legacy,$modules,$aliases): void {
    $evidence=rc5qa_evidence();
    p6_quiz_attempt_legacy_projection([$legacy(7),$legacy(7)],
        [rc5qa_candidate(7,101,'quiz|a','finished',8.25,9001,1)],$modules,$aliases,$aliases,$evidence);
},'QUIZ_ATTEMPT_TRANSPORT_PREVIEW_UNEXPECTED');
echo "LEGACY_QUIZ_TRANSPORT_OK old_cli_regressions=passed same_names=preserved extras=blocked orphan=projected preview=blocked\n";
$evidence=rc5qa_evidence();
$projected=p6_quiz_attempt_legacy_projection([$legacy(7),$legacy(7)],
    [rc5qa_candidate(7,101),rc5qa_candidate(7,102)],$modules,
    ['quiz|evaluación'=>[101]],['quiz|evaluación'=>[102]],$evidence);
rc5qa_check(array_column($projected,'activity_key')===['quiz|a','quiz|b'] &&
    $evidence['quiz_attempt_projection']['overlapping_idnumber_and_title_aliases']===true,
    'An idnumber and title overlap must preserve both independently proved attempts.');
rc5qa_block(static function() use ($legacy,$modules): void {
    $evidence=rc5qa_evidence();
    p6_quiz_attempt_legacy_projection([$legacy(7),$legacy(8)],
        [rc5qa_candidate(7,101),rc5qa_candidate(7,102)],$modules,
        ['quiz|evaluación'=>[101]],['quiz|evaluación'=>[102]],$evidence);
},'QUIZ_ATTEMPT_TRANSPORT_UNEXPLAINED');

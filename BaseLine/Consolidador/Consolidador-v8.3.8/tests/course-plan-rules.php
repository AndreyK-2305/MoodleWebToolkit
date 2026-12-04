<?php
// Read-only native PHP/Moodle regression probe; only synthetic course metadata.
declare(strict_types=1);
define('CLI_SCRIPT', true);
require('/var/www/html/config.php');
require_once('/opt/consolidator/phase5-lib.php');
require_once('/opt/consolidator/CoursePlanRules.php');
$courses = [
    ['source_course_id' => 308, 'shortname' => 'calculo integral'],
    ['source_course_id' => 318, 'shortname' => 'CALCULO  INTEGRAL '],
    ['source_course_id' => 9, 'shortname' => 'unico'],
];
$first = p6_course_code_allocations(['sistemas' => ['courses' => $courses]], ['sistemas' => 'SIS']);
$second = p6_course_code_allocations(['sistemas' => ['courses' => array_reverse($courses)]], ['sistemas' => 'SIS']);
ksort($first); ksort($second);
if ($first !== $second || $first['sistemas|308']['code'] !== 'SIS-calculo-integral-308'
        || $first['sistemas|318']['code'] !== 'SIS-calculo-integral-318'
        || $first['sistemas|9']['code'] !== 'SIS-unico') {
    throw new RuntimeException('Course code allocation regression.');
}
try {
    p6_course_code_allocations(['sistemas' => ['courses' => [...$courses,
        ['source_course_id' => 10, 'shortname' => 'calculo-integral-308']]]], ['sistemas' => 'SIS']);
    throw new LogicException('An occupied explicit code must require review.');
} catch (RuntimeException $expected) {
    if (!str_contains($expected->getMessage(), 'también colisiona')) { throw $expected; }
}
$enrolment = ['source_user_id' => 1, 'target_user_id' => 7, 'target_username' => 'technical', 'enrol_method' => 'self', 'enrol_status' => 0];
if (count(p6_enrolment_multiset([$enrolment, $enrolment], [])) !== 2) {
    throw new RuntimeException('Multiple enrolment instances were lost.');
}
echo json_encode(['validation' => 'passed', 'course_codes' => array_column($first, 'code'), 'moodle_writes' => false]), PHP_EOL;

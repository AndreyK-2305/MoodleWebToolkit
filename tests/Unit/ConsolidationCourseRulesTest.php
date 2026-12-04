<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../BaseLine/Consolidador/Consolidador-v8.3.3/scripts/CoursePlanRules.php';

class ConsolidationCourseRulesTest extends TestCase
{
    public function test_multiple_instances_are_preserved_including_distinct_statuses(): void
    {
        $row = ['source_user_id' => 1, 'target_user_id' => 7, 'target_username' => 'technical', 'enrol_method' => 'self', 'enrol_status' => 0];
        $this->assertCount(3, \p6_enrolment_multiset([$row, $row, [...$row, 'enrol_status' => 1]], []));
    }

    public function test_only_approved_equivalent_accounts_can_collapse_enrolments(): void
    {
        $row = ['source_user_id' => 1, 'target_user_id' => 7, 'target_username' => 'technical', 'enrol_method' => 'self', 'enrol_status' => 0];
        $rows = [$row, $row, [...$row, 'source_user_id' => 2], [...$row, 'source_user_id' => 2]];
        $this->assertCount(2, \p6_enrolment_multiset($rows, [7 => ['source_user_ids_parsed' => [1, 2]]]));
        $this->expectException(RuntimeException::class);
        \p6_enrolment_multiset($rows, []);
    }

    public function test_multiplicity_mismatch_blocks_a_merge(): void
    {
        $row = ['source_user_id' => 1, 'target_user_id' => 7, 'target_username' => 'technical', 'enrol_method' => 'self', 'enrol_status' => 0];
        $this->expectException(RuntimeException::class);
        \p6_enrolment_multiset([$row, $row, [...$row, 'source_user_id' => 2]], [7 => ['source_user_ids_parsed' => [1, 2]]]);
    }
}

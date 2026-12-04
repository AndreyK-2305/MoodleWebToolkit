<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../BaseLine/Consolidador/Consolidador-v8.3.4/scripts/AppliedDegradationPlan.php';

class AppliedDegradationPlanTest extends TestCase
{
    public function test_old_applied_plan_is_preserved_but_unsealed_or_changed_inputs_are_rejected(): void
    {
        $dependencies = ['course_backup_sha256' => str_repeat('a', 64), 'batch_manifest_sha256' => str_repeat('b', 64),
            'course_inventory_sha256' => str_repeat('c', 64), 'course_resolution_sha256' => str_repeat('d', 64)];
        $plan = [...$dependencies, 'schema_version' => '1.1', 'analyzer_version' => '2.3',
            'course_key' => 'COURSE-SYNTHETIC-AAAAAAAAAAAA', 'worker_course_precheck' => true, 'blocking_errors' => 0];
        $sha = hash('sha256', json_encode($plan));
        $checkpoint = ['checkpoint_status' => 'applied', 'course_key' => $plan['course_key'],
            'source_backup_sha256' => $dependencies['course_backup_sha256'],
            'manifest_sha256' => $dependencies['batch_manifest_sha256'], 'degradation_plan_sha256' => $sha];
        $this->assertTrue(\p6_applied_degradation_plan_matches($plan, $checkpoint, $dependencies, $sha));
        $this->assertFalse(\p6_applied_degradation_plan_matches($plan, $checkpoint, $dependencies, str_repeat('e', 64)));
        $this->assertFalse(\p6_applied_degradation_plan_matches($plan, [...$checkpoint, 'checkpoint_status' => 'pending'], $dependencies, $sha));
        $this->assertFalse(\p6_applied_degradation_plan_matches($plan, $checkpoint,
            [...$dependencies, 'course_resolution_sha256' => str_repeat('f', 64)], $sha));
        $this->assertFalse(\p6_applied_degradation_plan_matches([...$plan, 'blocking_errors' => 1], $checkpoint, $dependencies, $sha));
    }
}

<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../BaseLine/Consolidador/Consolidador-v8.3.4/scripts/LegacyQuizCapacity.php';

class LegacyQuizCapacityTest extends TestCase
{
    public function test_transport_is_covered_without_reusing_a_legacy_row_or_inventing_an_activity(): void
    {
        $sources = [['count' => 2, 'modules' => [10, 20]], ['count' => 1, 'modules' => [10]]];
        $this->assertTrue(\p6_legacy_quiz_capacity_covers($sources, [10 => 1, 20 => 2]));
        $this->assertFalse(\p6_legacy_quiz_capacity_covers($sources, [10 => 1, 20 => 3]));
        $this->assertFalse(\p6_legacy_quiz_capacity_covers($sources, [30 => 1]));
        $this->assertTrue(\p6_legacy_quiz_capacity_covers([['count' => 3, 'modules' => []]], []));
        $this->assertFalse(\p6_legacy_quiz_capacity_covers([], [10 => 1]));
        $this->assertFalse(\p6_legacy_quiz_capacity_covers([['count' => 1, 'modules' => [10, 20]]], [10 => 1, 20 => 1]));
    }
}

<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../BaseLine/Consolidador/Consolidador-v8.3.4/scripts/SubmissionAttemptRows.php';

class SubmissionAttemptRowsTest extends TestCase
{
    public function test_native_latest_semantics_keep_history_and_separate_groups(): void
    {
        $first = ['source_user_id' => 0, 'group_id' => 10, 'attempt_number' => 0, 'latest' => 1, 'status' => 'submitted'];
        $rows = [$first, [...$first, 'attempt_number' => 1, 'latest' => 0, 'status' => 'reopened'], [...$first, 'group_id' => 20]];
        $original = $rows;
        $effective = \p5_effective_submission_rows($rows, ['activity_key' => 'assign|technical']);
        $this->assertSame(['reopened', 'submitted'], array_column($effective, 'status'));
        $this->assertSame($original, $rows);
        $this->assertSame([], \p5_effective_submission_rows([$first, [...$first, 'attempt_number' => 1, 'status' => 'new']], []));
        $this->assertCount(1, \p5_effective_submission_rows([[...$first, 'group_id' => null, 'attempt_number' => null]], []));
    }

    public function test_duplicate_attempts_cannot_be_silently_collapsed(): void
    {
        $row = ['source_user_id' => 1, 'group_id' => 0, 'attempt_number' => 0, 'latest' => 1, 'status' => 'submitted'];
        $this->expectException(RuntimeException::class);
        \p5_effective_submission_rows([$row, $row], []);
    }
}

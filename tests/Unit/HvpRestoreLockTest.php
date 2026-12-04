<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../BaseLine/Consolidador/Consolidador-v8.3.4/scripts/HvpRestoreLock.php';

class HvpRestoreLockTest extends TestCase
{
    public function test_only_hvp_courses_share_a_lock_and_timeout_is_not_silently_ignored(): void
    {
        $this->assertNull(\p6_acquire_hvp_restore_lock(['module_types' => 'assign|forum|h5pactivity'],
            fn () => $this->fail('Unrelated restores must not serialize.'))['lock']);
        $object = new \stdClass;
        $result = \p6_acquire_hvp_restore_lock(['module_types' => 'assign|hvp'], function ($name) use ($object) {
            $this->assertSame('hvp-shared-libraries', $name);

            return $object;
        });
        $this->assertSame($object, $result['lock']);
        $this->assertGreaterThanOrEqual(0, $result['wait_seconds']);
        $this->expectException(RuntimeException::class);
        \p6_acquire_hvp_restore_lock(['module_types' => 'hvp'], fn () => false);
    }
}

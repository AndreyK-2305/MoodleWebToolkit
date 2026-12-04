<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../BaseLine/Consolidador/Consolidador-v8.3.4/scripts/MissingPayloadPolicy.php';

class MissingPayloadPolicyTest extends TestCase
{
    public function test_unexpected_absent_bytes_warn_without_claiming_known_source_corruption(): void
    {
        $rule = \p6_missing_payload_rule(false, false, null);
        $this->assertFalse($rule['blocking']);
        $this->assertSame('unexpected_missing_payload_warning', $rule['classification']);
        $this->assertSame('omit_missing_with_warning', $rule['action']);
    }

    public function test_explicit_authorizations_and_existing_source_classifications_are_retained(): void
    {
        $rule = \p6_missing_payload_rule(false, false, ['reason' => 'Autorización concreta del administrador.']);
        $this->assertSame('unexpected_missing_payload_approved', $rule['classification']);
        $this->assertSame('Autorización concreta del administrador.', $rule['reason']);
        $this->assertFalse($rule['blocking']);
        $this->assertSame('known_source_degradation', \p6_missing_payload_rule(false, true, null)['classification']);
        $this->assertSame('user_icon_missing_payload_warning', \p6_missing_payload_rule(true, false, null)['classification']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Verification\StripeIdentityProvider as P;
use PHPUnit\Framework\TestCase;

final class StripeIdentityOutcomeTest extends TestCase
{
    public function testMapsStripeEventsToOurStatuses(): void
    {
        $this->assertSame(['verified', null], P::outcome('identity.verification_session.verified', []));
        $this->assertSame(['failed', 'Cancelled'], P::outcome('identity.verification_session.canceled', []));
        $this->assertSame(['expired', 'Stripe: document_expired'], P::outcome('identity.verification_session.requires_input', ['last_error' => ['code' => 'document_expired']]));
        $this->assertSame(['failed', 'Stripe: consent_declined'], P::outcome('identity.verification_session.requires_input', ['last_error' => ['code' => 'consent_declined']]));
        $this->assertNull(P::outcome('identity.verification_session.requires_input', ['last_error' => null]), 'Not an outcome yet');
        $this->assertNull(P::outcome('identity.verification_session.processing', []));
        $this->assertNull(P::outcome('identity.verification_session.redacted', []));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\Browser;
use Tests\Support\FakeStripe;
use Tests\Support\IntegrationTestCase;
use Tests\Support\TestEnvironment;

/** Identity check with Stripe Identity: hosted check, outcome only from signed webhooks, badge follows. */
final class StripeIdentityTest extends IntegrationTestCase
{
    private static FakeStripe $stripe;
    private static string $app;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$stripe = FakeStripe::start();
        self::$app = TestEnvironment::server(self::$stripe->appEnv(['IDENTITY_PROVIDER' => 'stripe']));
    }

    /** Verified email + mobile; starts a Stripe Identity check. Returns [browser, userId, sessionId]. */
    private function startCheck(): array
    {
        $email = $this->uniqueEmail('idcheck');
        $id = $this->createUser($email);
        $this->db()->exec("UPDATE users SET phone = '+4477009" . str_pad((string) $id, 5, '0', STR_PAD_LEFT) . "', phone_verified_at = UTC_TIMESTAMP() WHERE id = {$id}");
        $b = new Browser(self::$app);
        $b->login($email, 'correct-horse');
        $r = $b->post('/verify/identity');
        $this->assertSame(303, $r->status);
        $this->assertStringStartsWith('https://verify.stripe.com/start/test_', (string) $r->location());
        $session = (string) $this->db()->query("SELECT provider_reference FROM user_verifications WHERE user_id = {$id} AND type = 'identity' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $this->assertStringStartsWith('vs_', $session);
        return [$b, $id, $session];
    }

    private function webhook(string $type, array $object): array
    {
        [$payload, $sig] = FakeStripe::event($type, $object);
        return FakeStripe::deliver(self::$app, $payload, $sig);
    }

    private function identityStatus(int $userId): array
    {
        return $this->db()->query("SELECT v.status, v.provider, v.detail, u.identity_verified_at IS NOT NULL AS verified FROM user_verifications v JOIN users u ON u.id = v.user_id
            WHERE v.user_id = {$userId} AND v.type = 'identity' ORDER BY v.id DESC LIMIT 1")->fetch();
    }

    public function testVerifiedCheckEarnsTheBadge(): void
    {
        [$b, $userId, $session] = $this->startCheck();
        $created = self::$stripe->requests('/v1/identity/verification_sessions');
        $params = end($created)['params'];
        $this->assertSame('document', $params['type']);
        $this->assertSame('true', $params['options']['document']['require_matching_selfie']);
        $this->assertStringEndsWith('/profile?identity=returned', $params['return_url']);
        $this->assertSame((string) $userId, $params['metadata']['user_id']);

        // Back from Stripe before the result arrives: "waiting", no badge.
        $this->assertStringContainsString("we're waiting for the result", str_replace('&#039;', "'", $b->get('/profile?identity=returned')->body));
        $this->assertStringNotContainsString('RentNReturn Verified ✓', (new Browser(self::$app))->get("/people/{$userId}")->body);

        $this->assertSame([200, 'identity_verified'], $this->webhook('identity.verification_session.verified', ['id' => $session, 'object' => 'identity.verification_session', 'status' => 'verified']));
        $this->assertSame(['status' => 'verified', 'provider' => 'stripe_identity', 'detail' => null, 'verified' => 1], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $this->identityStatus($userId)));
        $this->assertStringContainsString('RentNReturn Verified ✓', (new Browser(self::$app))->get("/people/{$userId}")->body);
    }

    public function testFailedExpiredAndCancelledChecksDoNotVerify(): void
    {
        foreach ([
            ['identity.verification_session.requires_input', ['last_error' => ['code' => 'document_expired']], 'expired', 'Stripe: document_expired'],
            ['identity.verification_session.requires_input', ['last_error' => ['code' => 'selfie_face_mismatch']], 'failed', 'Stripe: selfie_face_mismatch'],
            ['identity.verification_session.canceled', [], 'failed', 'Cancelled'],
        ] as [$type, $extra, $status, $detail]) {
            [, $userId, $session] = $this->startCheck();
            $this->webhook($type, ['id' => $session, 'object' => 'identity.verification_session'] + $extra);
            $this->assertSame(['status' => $status, 'provider' => 'stripe_identity', 'detail' => $detail, 'verified' => 0], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $this->identityStatus($userId)), $type);
        }
        // "Still needs input" with no error is not an outcome yet.
        [, $userId, $session] = $this->startCheck();
        $this->assertSame([200, 'ignored'], $this->webhook('identity.verification_session.requires_input', ['id' => $session, 'object' => 'identity.verification_session', 'last_error' => null]));
        $this->assertSame('pending', $this->identityStatus($userId)['status']);
        $this->assertSame([200, 'unknown_identity_session'], $this->webhook('identity.verification_session.verified', ['id' => 'vs_not_ours', 'object' => 'identity.verification_session']));
    }

    public function testVerificationCanBeWithdrawnByStripeLater(): void
    {
        [, $userId, $session] = $this->startCheck();
        $this->webhook('identity.verification_session.verified', ['id' => $session, 'object' => 'identity.verification_session']);
        $this->assertSame(1, (int) $this->identityStatus($userId)['verified']);
        // Stripe later reports the session needs input again (e.g. re-check required).
        $this->webhook('identity.verification_session.requires_input', ['id' => $session, 'object' => 'identity.verification_session', 'last_error' => ['code' => 'document_expired']]);
        $this->assertSame(0, (int) $this->identityStatus($userId)['verified']);
        $this->assertStringNotContainsString('RentNReturn Verified ✓', (new Browser(self::$app))->get("/people/{$userId}")->body);
    }
}

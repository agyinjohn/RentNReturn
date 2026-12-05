<?php

declare(strict_types=1);

namespace App\Verification;

use App\Payments\StripeGateway;

/**
 * Stripe Identity: the user photographs an ID document and takes a selfie on Stripe's hosted page
 * (verify.stripe.com). Stripe keeps the images; we store only the session ID and the outcome, which arrives by
 * signed webhook (identity.verification_session.*) and is applied with IdentityVerification::recordResult().
 */
final class StripeIdentityProvider implements IdentityProvider
{
    public const NAME = 'stripe_identity';

    public function __construct(private StripeGateway $stripe)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function available(): bool
    {
        return true;
    }

    public function start(int $userId, string $returnUrl): array
    {
        $session = $this->stripe->createIdentitySession($userId, $returnUrl);
        return ['reference' => $session['id'], 'redirect_url' => $session['url']];
    }

    /**
     * Map a Stripe VerificationSession webhook to our status, or null if it needs no action
     * (e.g. "processing", or a redaction).
     *
     * @return array{0: string, 1: ?string}|null [status, detail]
     */
    public static function outcome(string $eventType, array $session): ?array
    {
        $error = $session['last_error']['code'] ?? null;
        return match ($eventType) {
            'identity.verification_session.verified' => ['verified', null],
            'identity.verification_session.canceled' => ['failed', 'Cancelled'],
            // requires_input with an error = this attempt failed (the user can try again with a new check).
            'identity.verification_session.requires_input' => $error !== null
                ? [in_array($error, ['document_expired'], true) ? 'expired' : 'failed', mb_substr('Stripe: ' . $error, 0, 255)]
                : null,
            default => null,
        };
    }
}

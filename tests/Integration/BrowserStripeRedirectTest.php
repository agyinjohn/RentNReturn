<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Booking\BookingService;
use Tests\Support\FakeStripe;
use Tests\Support\IntegrationTestCase;
use Tests\Support\TestEnvironment;

/**
 * In a real browser, "Pay" and "Set up payouts" must reach Stripe. Browsers enforce the Content-Security-Policy
 * form-action directive on the redirect after a form POST — a bug no HTTP-level test can see.
 * Needs Node.js with Playwright and Chromium; skipped where they are not installed.
 */
final class BrowserStripeRedirectTest extends IntegrationTestCase
{
    public function testPayAndPayoutSetupButtonsReachStripeInARealBrowser(): void
    {
        $root = trim((string) @shell_exec('npm root -g 2>/dev/null'));
        if ($root === '' || !is_dir($root . '/playwright')) {
            $this->markTestSkipped('Playwright is not installed (npm install -g playwright && npx playwright install chromium).');
        }
        $fake = FakeStripe::start();
        $app = TestEnvironment::server($fake->appEnv(['IDENTITY_PROVIDER' => 'stripe']));
        $ownerEmail = $this->uniqueEmail('owner');
        $renterEmail = $this->uniqueEmail('renter');
        $ownerId = $this->createUser($ownerEmail);
        $renterId = $this->createUser($renterEmail);
        $config = require dirname(__DIR__, 2) . '/config/app.php';
        $bookings = new BookingService($this->db(), $config['bookings']);
        $requestId = $bookings->requestRental($renterId, $this->createListing($ownerId, 1599), $this->day(5), $this->day(7), null);
        $bookings->approve($ownerId, $requestId);

        $cmd = sprintf('node %s %s %s %s %s %d 2>&1', escapeshellarg(dirname(__DIR__) . '/browser/stripe_redirects.js'),
            escapeshellarg($app), escapeshellarg($renterEmail), escapeshellarg($ownerEmail), escapeshellarg('correct-horse'), $requestId);
        $output = (string) shell_exec($cmd);
        $result = json_decode(trim((string) strrchr("\n" . trim($output), "\n")), true);
        $this->assertIsArray($result, "Browser script failed:\n" . $output);

        $this->assertSame([], $result['pay']['csp'], 'No CSP violation when paying');
        $this->assertStringStartsWith('https://checkout.stripe.com/c/pay/cs_test_', (string) $result['pay']['reached'], 'Pay must reach Stripe Checkout');
        $this->assertSame([], $result['onboard']['csp'], 'No CSP violation when setting up payouts');
        $this->assertStringStartsWith('https://connect.stripe.com/setup/', (string) $result['onboard']['reached'], 'Set up payouts must reach Stripe Connect');
        $this->assertSame([], $result['identity']['csp'], 'No CSP violation when verifying identity');
        $this->assertStringStartsWith('https://verify.stripe.com/start/', (string) $result['identity']['reached'], 'Verify identity must reach Stripe Identity');
    }
}

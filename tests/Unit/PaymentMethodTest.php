<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Payments\PaymentService;
use PHPUnit\Framework\TestCase;

final class PaymentMethodTest extends TestCase
{
    public function testReadsWalletBrandAndLastFourFromAStripeCharge(): void
    {
        $applePay = ['type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'wallet' => ['type' => 'apple_pay', 'dynamic_last4' => '1881', 'apple_pay' => []]]];
        $this->assertSame(['type' => 'apple_pay', 'brand' => 'visa', 'last4' => '1881'], PaymentService::paymentMethod($applePay));

        $card = ['type' => 'card', 'card' => ['brand' => 'mastercard', 'last4' => '4444', 'wallet' => null]];
        $this->assertSame(['type' => 'card', 'brand' => 'mastercard', 'last4' => '4444'], PaymentService::paymentMethod($card));

        $this->assertSame(['type' => null, 'brand' => null, 'last4' => null], PaymentService::paymentMethod([]));
        $odd = ['type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '42x2']];
        $this->assertNull(PaymentService::paymentMethod($odd)['last4'], 'Only exactly four digits are kept');
    }

    public function testDescribesHowTheRenterPaid(): void
    {
        $this->assertSame('Apple Pay (Visa •••• 1881)', PaymentService::describeMethod(['payment_method' => 'apple_pay', 'card_brand' => 'visa', 'card_last4' => '1881']));
        $this->assertSame('Google Pay (Mastercard •••• 4444)', PaymentService::describeMethod(['payment_method' => 'google_pay', 'card_brand' => 'mastercard', 'card_last4' => '4444']));
        $this->assertSame('card (Amex •••• 0005)', PaymentService::describeMethod(['payment_method' => 'card', 'card_brand' => 'amex', 'card_last4' => '0005']));
        $this->assertSame('card', PaymentService::describeMethod(['payment_method' => null]), 'Payments from before Step 5');
        $this->assertSame('card', PaymentService::describeMethod(null));
    }
}

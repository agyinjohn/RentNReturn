# Step 5 report — Apple Pay, Google Pay and cards

Prepared for Darren / RentNReturn, following "What to send Darren after each stage". Branch:
`claude/client-requirements-review-w0l4ht`. Builds on Steps 0–4.

## First: a bug fix that affected Step 4

While preparing this step, testing in a real browser (Chromium) showed that **the "Pay £X securely" button did not
work**: the browser refused to leave our site for Stripe's payment page. The site's security policy (CSP
`form-action`) only allowed forms to go to our own pages, and browsers also apply that rule to the redirect that
follows a form. **The owners' "Set up payouts with Stripe" button had the same problem.**

The automated tests could not see it, because they talk to the site directly rather than through a browser.

- **Fix:** the policy now allows forms to lead to exactly two outside pages: Stripe's hosted checkout
  (`checkout.stripe.com`) and Stripe Connect onboarding/dashboard (`connect.stripe.com`). Nothing else.
- **New real-browser test** (`tests/browser/stripe_redirects.js`, run by `BrowserStripeRedirectTest`): it logs in as a
  renter and clicks **Pay**, then logs in as an owner and clicks **Set up payouts** in Chromium. It checks that the browser
  heads to Stripe and that no security-policy violation is reported. **Proven both ways:** it passes with the fix
  and fails on the old policy. It now runs in CI on every push (Chromium is installed there).

## What changed

| Checklist item | Status | How |
|---|---|---|
| Use Stripe's supported checkout rather than separate wallet systems | ✅ | Payment uses **Stripe Checkout** (Stripe's hosted payment page). Apple Pay and Google Pay are part of Stripe's card payment method and appear there automatically. No wallet code of our own. |
| Register/verify the payment domain "as required" | ✅ — **not required** | Domain registration is only needed when wallet buttons are embedded on *our own* pages (Stripe Elements / Express Checkout Element). With Stripe's hosted Checkout, the wallets run on Stripe's domain, which Stripe has already verified. `/.well-known/` stays reachable in case embedded buttons are added later. |
| Show Apple Pay only when the device/browser is eligible | ✅ (by Stripe) | Stripe Checkout shows Apple Pay only in Safari on Apple devices with a card in Wallet, and Google Pay only in Chrome/Android with a saved card. |
| Always keep normal card checkout available | ✅ | Checkout is set to **cards only** (`payment_method_types: card`). Card entry is always shown, and the wallets ride on top of it. This also deliberately **excludes slow methods** (bank debits, bank transfers). Those can settle days later, after the booking's payment deadline has released the dates. |
| Never mark paid just because the browser shows success; wait for the webhook | ✅ (Step 4) | Unchanged: only the signed Stripe webhook confirms a booking. Returning from Checkout shows "confirming". |
| One booking/payment per payment, survives refresh/retry, handles failure/cancellation | ✅ | Covered by the Step 4 tests, plus a new test that repeats the flow for **Apple Pay, Google Pay and a plain card**: each makes exactly one payment and one charge, even with the return page refreshed and Stripe re-sending the event. |

### New: how the renter paid
When a payment is confirmed, the app reads the charge from Stripe and stores the **payment method** (`card`,
`apple_pay` or `google_pay`), **card brand** and **last 4 digits**. Never the card number, which stays at Stripe.
The booking page shows, for example, *"Paid £47.97 on 5 Dec 2026, 14:02 with Apple Pay (Visa •••• 1881)"*. With a wallet, the
last 4 are the wallet's device number, the same ones the renter sees in Apple/Google Wallet. The Pay button now says
*"Card, Apple Pay or Google Pay, on Stripe's secure payment page"*.

## Database migration
`storage/migrations/2026_12_05_step5_wallets.sql` adds `payments.payment_method`, `card_brand` and `card_last4`. Back up,
then `php bin/migrate.php`, staging first. Earlier payments show as "card".

## Test results
`composer test`: **173 tests, 1,358 assertions, all passing** locally (PHP 8.3 + MariaDB 10.11), including the
real-browser test. New tests:
- `BrowserStripeRedirectTest`: Pay → Stripe Checkout and Set up payouts → Stripe Connect in real Chromium, with no CSP violations.
- `PaymentFlowTest::testWalletAndCardPaymentsAreRecorded`: Apple Pay, Google Pay and card each record correctly, and each still gives one payment and one charge after a refresh and a re-sent event.
- `PaymentFlowTest`: the checkout request now asserts cards only.
- `PaymentMethodTest`: reading the wallet, brand and last 4 from a Stripe charge, and the wording shown to users.
- `CsrfAndSessionTest`: the security policy allows exactly our site plus Stripe's two hosted pages.

## Still to do on staging (needs real devices; cannot be done from here)

Stripe **test mode** with a real HTTPS staging domain.

| Device / browser | Expected | Test with |
|---|---|---|
| iPhone, Safari, card in Apple Wallet | Apple Pay button at the top of Stripe Checkout | Apple Pay accepts real cards in test mode; you are not charged |
| Mac, Safari, Apple Pay set up | Apple Pay button | as above |
| Android, Chrome, card saved in Google | Google Pay button | Google Pay test cards |
| Desktop Chrome, signed in with a saved card | Google Pay button | as above |
| Any browser, no wallet (e.g. Firefox) | Card form only, no wallet buttons | `4242 4242 4242 4242`, any future date, any CVC |
| Declined card | Error on Stripe's page; booking stays "awaiting payment" | `4000 0000 0000 0002` |
| Card needing 3-D Secure | Bank check pop-up, then success | `4000 0025 0000 3155` |

For each: one booking, confirmed only after the webhook; refreshing the page or pressing back does not create a
second payment; the booking page shows the right "Paid with …" line.

**Stripe dashboard (test mode):** Settings → Payment methods → make sure **Cards**, **Apple Pay** and **Google Pay**
are on. They are on by default for new accounts.

## How to demo (Stop & show Darren)
On staging: pay one booking with Apple Pay on an iPhone, one with Google Pay on Android/Chrome, one by card on a
laptop. Show each booking page ("Paid with Apple Pay…", "…Google Pay…", "…card…") and the three payments in Stripe → Payments.

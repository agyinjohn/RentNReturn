# Stripe Identity — the last part of the Verified badge

Prepared for Darren / RentNReturn. Branch `claude/client-requirements-review-w0l4ht`.

The **RentNReturn Verified ✓** badge needs three things: a verified **email**, a verified **mobile** (SMS code) and a
verified **identity**. Email and mobile were already live. Identity now has a real provider, **Stripe Identity**.

| What | How |
|---|---|
| The check | The member taps **Verify identity** on their profile and goes to Stripe's hosted page. They photograph their passport or driving licence and take a **live selfie**, which must match the photo ID. Nothing is uploaded to our server. |
| The result | It comes **only** from Stripe's signed webhook, never from the member's browser. Verified → the identity tick and, with email and mobile done, the badge. Failed, expired document or cancelled → no badge, and the reason is kept. |
| Coming back | "Thanks — we're waiting for the result", until the webhook arrives (usually seconds). |
| Later changes | If Stripe later withdraws a verification, the badge disappears straight away. Admins can also withdraw it (Step 7). |
| Browser check | A real-browser test clicks **Verify identity** and proves the page reaches `verify.stripe.com`, with no security-policy block. Step 5 hit exactly that bug on the payment buttons. |

## To switch it on
1. Stripe dashboard → **Identity** → activate it (same account as payments).
2. Add three webhook events: `identity.verification_session.verified`, `identity.verification_session.requires_input` and `identity.verification_session.canceled`.
3. Set `IDENTITY_PROVIDER=stripe`.

**Cost:** Stripe charges per completed check, roughly £1–£1.50. **Decision for Darren:** should RentNReturn absorb the cost, or limit it (for example, owners only)?

## Tests
- `StripeIdentityTest` covers start → Stripe; a verified webhook → badge; expired, failed and cancelled → no badge; unknown sessions are ignored; a later withdrawal removes the badge.
- `StripeIdentityOutcomeTest` covers how each Stripe event maps to our statuses.
- The `BrowserStripeRedirectTest` identity step needs Playwright.

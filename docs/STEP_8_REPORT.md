# Step 8 report — notifications, privacy and account controls

Prepared for Darren / RentNReturn. Branch `claude/client-requirements-review-w0l4ht`.

## What changed

| Checklist item | Status | How |
|---|---|---|
| Notifications for request, approval/payment required, payment confirmed, cancellation, collection/handover, return and disputes | ✅ | Emails go to the right person at every step: **new request** (owner); **approved, please pay by [deadline]** (renter); **declined** / **withdrawn** / **expired**; **booking confirmed** (renter) and **booking paid** (owner); **ready for collection**; **handed over**; **item returned** (owner); **rental complete**; **booking released** (deadline passed); **booking cancelled**; **problem reported** and **decision made**; **refund issued** (with amount); **you've been paid** (owner, with amount). Each email links to the booking page. The deadline in the "please pay" email is the same as on the booking page (tested). |
| Reliable delivery | ✅ | Messages are written to an outbox **in the same database transaction as the change**. A message can't be lost, and none is sent for a change that didn't happen (tested: a refused approval sends nothing). They're sent right after the page loads, and the hourly job retries failures, up to 5 attempts. |
| Texts | ✅ (optional) | Renters can opt in to a **text** when a booking is approved (pay now) and when it's paid. Only to a verified mobile; off by default. |
| Preferences separate from necessary messages | ✅ | Profile → **Messages**: booking emails are always sent, since they're needed to run a booking. **Texts** and **news/tips** (marketing) are separate opt-ins, both off by default. The time of marketing consent is recorded. |
| Re-verify changed email/mobile | ✅ | **Email:** needs the current password. A confirmation link goes to the **new** address and the email changes only when it's clicked. The **old address is told**, other sessions are signed out, and the link works once. Asking for an address that's already in use looks identical but does nothing, so it can't be used to find accounts. **Mobile:** a new number has to be verified by SMS code (Step 3). |
| Account closure with legal/payment record retention | ✅ | Profile → **Close your account** (type CLOSE plus password). Refused while a booking, payout or dispute is in progress. It withdraws open requests (the other person is told), unpublishes listings, **deletes listing photos**, **removes name, email, mobile, display name and verification status**, and blocks login. **Booking, payment, refund, payout, ledger, dispute and audit records are kept**, linked to an anonymous "Closed account". |
| Data access / export | ✅ | Profile → **Download my data**: a JSON file of the account, verification history, listings, requests, bookings, payments, payouts, messages written and notifications. Only the user's own data (tested). Limited to 5 downloads an hour. |
| Keep private contact, identity and payment information off public pages | ✅ (Step 3) | Public pages show the display name or first name only (tested in Steps 3 and 8). |

Retention periods, what we hold and where, and the remaining legal tasks (privacy policy, ICO registration,
processor agreements) are in **`docs/PRIVACY_AND_RETENTION.md`**. The periods there are suggestions for a solicitor to confirm.

## Database migration
`storage/migrations/2026_12_08_step8_notifications_privacy.sql`:
- adds `users.notify_sms`, `marketing_opt_in_at`, `pending_email` and `closed_at`;
- adds the `notifications` outbox table.

Back up, then `php bin/migrate.php`, staging first.

## Test results
`composer test`: **195 tests, 1,590 assertions, all passing**. New: `NotificationsAndAccountTest` (8 tests).

| Pass gate | Test |
|---|---|
| **Full renter/owner journey and the notifications each side receives** | `testEachSideIsToldAtEveryStepOfTheJourney`: request → approval → Stripe payment → handover → return → completion → payout. It checks the exact emails each side receives, in order, including "You've been paid £43.17". |
| Other messages | decline, withdraw, deadline expiry from the hourly job (both sides), and nothing sent for a refused change |
| Texts | only with opt-in **and** a verified mobile; opt-out works |
| Email change | password required; confirmed from the new inbox; old address told; other sessions signed out; single-use link; taken address reveals nothing |
| Export / closure | own data only; closure blocked while a booking is active; personal data and photos removed, records kept, login blocked, audit entry |

## Decisions for Darren
1. **Wording of the messages:** the current texts are in `src/Notifications/Notifier.php`. Easy to change once he's happy with the tone.
2. **Retention periods** (`docs/PRIVACY_AND_RETENTION.md`): confirm with a solicitor. Automatic deletion is a small job once they're agreed.
3. **Texts cost money** (about 4p each in the UK via Twilio). Currently only two moments per booking, and only for renters who opt in.

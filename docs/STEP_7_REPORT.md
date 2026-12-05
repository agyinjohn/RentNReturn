# Step 7 report — admin, disputes and audit trail

Prepared for Darren / RentNReturn. Branch `claude/client-requirements-review-w0l4ht`. Builds on Steps 0–5.
(Step 6, deposits and cancellation rules, waits for the agreed policy.)

## What changed

| Checklist item | Status | How |
|---|---|---|
| Proper admin role, not a hidden URL | ✅ | `users.role` = `admin`, granted only from the server command line: `php bin/admin.php grant <email> "<reason>"`. The account must have a verified email. Granting or revoking signs the person out everywhere and is audit-logged. To everyone else, **every admin page returns "not found"**, so nothing reveals the admin area exists. |
| Admin can view users/verifications, listings, bookings, payments, refunds/payouts and disputes | ✅ | `/admin` overview, showing what needs attention: open disputes, failed refunds, held or failed payouts, failed Stripe webhooks. **Users:** search, details, verification history, their listings and bookings. **Listings:** search, photo count. **Bookings:** filter by status; each booking shows payments (and how they were paid), refunds, owner payout, the full money ledger, disputes, booking history and its audit entries. **Disputes:** open, resolved, chargebacks won or lost. **Audit log.** |
| Dispute record with reason, messages, evidence/photos, decision and amount | ✅ | Renter or owner: **Report a problem** on a paid booking (confirmed through to completed, and up to 14 days after the rental ends). They give a reason, a description and optionally an amount. Both sides then add **messages** and **photos**. Photos are stored privately, outside the website folder, and only the two parties and admins can open them. An admin records the **decision**: no refund, partial refund (amount) or full refund, with an explanation both parties see. |
| While a dispute is open | ✅ | The booking is marked **In dispute** (its normal steps pause) and the **owner's payout is held**. The decision lifts the hold: the payout is reduced in proportion to any refund, cancelled for a full refund, and sent once the rental is completed. |
| Keep RentNReturn disputes separate from bank/Stripe chargebacks | ✅ | Card chargebacks arrive from Stripe (`charge.dispute.created` / `closed`). They are recorded as a separate type, linked to the booking, and hold the payout. You respond to them in the Stripe dashboard. **Won:** hold lifted. **Lost:** the money taken back is recorded in the ledger and the payout stays held for an admin to decide. A re-sent Stripe event is harmless. |
| Log every important admin action: who, when, why, what changed | ✅ | `audit_log` (append-only): admin, time, action, record, **required reason**, **state before and after**, IP. It covers suspend/unsuspend, withdrawing identity verification, unpublishing a listing, refunds (including failed attempts), payout retries, dispute decisions and role changes. It's viewable per user, per booking and in full. |
| No typing payment statuses into the database | ✅ | Admins have **fixed actions only**: refund an amount, retry a payout, resolve a dispute, suspend, unpublish, withdraw verification. Each one runs the same booking and payment rules as everything else. There is no "set status" action at all; a test confirms such a request doesn't exist. |

Also added: **account suspension**. A suspended user is signed out immediately and can't log in, and is told the account is suspended.

## Database migration
`storage/migrations/2026_12_07_step7_admin_disputes.sql`:
- adds `users.role`, `suspended_at` and `suspension_reason`;
- adds the tables `disputes`, `dispute_messages`, `dispute_evidence` and `audit_log`.

Back up, then `php bin/migrate.php`, staging first.

**Setup:** after migrating, create the first admin with
`php bin/admin.php grant darren@… "Initial admin"`.

**Stripe:** add `charge.dispute.created` and `charge.dispute.closed` to the webhook endpoint's events.

## Test results
`composer test`: **187 tests, 1,521 assertions, all passing**. New: `AdminDisputesTest` (9 tests, run through the app against the fake Stripe).

| Pass gate | Test |
|---|---|
| **An admin can investigate a test dispute end to end without editing database rows, and every sensitive action appears in the audit log** | `testDisputeIsInvestigatedAndResolvedWithoutEditingTheDatabase`. The renter opens a dispute, adds a photo and messages; the owner replies; the booking pauses and the payout is held. Outsiders get "not found" for the dispute and its photo. The parties can't decide it. The admin reviews it and grants a £15.99 partial refund: it's refunded through Stripe, the owner's payout drops to £28.78 and the hold lifts. The decision is visible to both, and the audit entry has before/after. The rental then completes and the reduced payout is sent. |
| Admin area invisible to others | `testAdminAreaIsInvisibleToEveryoneElse`: 404 for every admin page, including a POST without a security token |
| Audited actions with required reasons | suspension (signs out, blocks login), withdrawing identity (badge disappears), unpublishing, refunds and payout retries, admin role from the command line only |
| Full refund, dispute rules, chargebacks | `testFullRefundDecisionCancelsThePayout`, `testDisputeRulesAreEnforced` (one open dispute per booking, amount limit, 14-day window, unpaid bookings can't be disputed), `testChargebacksAreRecordedSeparatelyAndHoldThePayout` |

**Bug the tests caught:** withdrawing someone's identity verification from the admin screen crashed. The admin's name and email were too long for the verification-history field. It's fixed: the history now stores a short `admin:<id>`, and the full details go in the audit log.

**Mutation checks:**
- Removing the admin-only check fails 2 tests.
- Not holding the payout when a dispute opens fails 1 test.

## Decisions for Darren
1. **Dispute window:** currently **14 days** after the rental ends (`DISPUTE_WINDOW_DAYS`).
2. **Who your admins are.** Each needs their own account with a verified email and a strong, unique password. Two-step login for admins is recommended before launch (not built yet).
3. **Lost chargebacks:** the owner's payout stays held and an admin decides whether the owner still gets paid. This links to the Step 6 damage/deposit policy.
4. **Refund after the owner has been paid** (e.g. a dispute opened after completion and payout): the refund is made and logged as needing a transfer reversal. The automatic reversal comes with Step 6.

## How to demo (Stop & show Darren)
1. Make yourself admin: `php bin/admin.php grant you@… "demo"`.
2. As renter, on a paid booking: **Report a problem** → describe it → add a photo and a message. The owner replies.
3. As admin: **Admin → Overview** shows the open dispute. Open it, check the booking's money (payout "held"), then record a partial refund with an explanation.
4. Show both parties' view of the decision, the refund in Stripe (test mode), the reduced payout, and **Admin → Audit log**.

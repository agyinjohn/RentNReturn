# Privacy, data retention and account controls

Working notes for RentNReturn's privacy policy. **Have a UK solicitor review before launch:** retention periods
are business and legal decisions, and the figures below are suggested starting points, not legal advice.

## What we hold, and where

| Data | Where | Who can see it |
|---|---|---|
| Name, email, mobile | `users` | The user; admins. **Never on public pages** (public pages use a display name or first name) |
| Password | `users.password_hash` (bcrypt) | Nobody; it can't be read back |
| Identity check | Status, provider and reference only (`user_verifications`). **Documents and selfies stay with the provider** | Admins see the status |
| Card details | **Never stored.** Stripe holds them. We keep brand and last 4 digits for receipts | The renter; admins |
| Owner bank / KYC details | **Never stored.** Stripe Connect holds them | The owner, in Stripe's dashboard |
| Listings and photos | `listings`, `public/uploads/listings` | Public once published |
| Bookings, payments, refunds, payouts, ledger | Booking and payment tables | The two parties (their own); admins |
| Dispute messages and photo evidence | `dispute_*`, `storage/uploads/evidence` (private) | The two parties; admins |
| Admin actions | `audit_log` (append-only) | Admins |
| Logs | `storage/logs` (IP, user ID, page; no passwords or card data) | Developers / admins |

## User controls (Profile page)
- **Messages:** booking emails are always sent because they are needed to run a booking. Texts (approval, payment) and news/tips are **optional opt-ins, off by default**.
- **Change email:** needs the current password. A link goes to the new address, the change happens when it's clicked, the old address is told, and other sessions are signed out.
- **Change mobile:** the new number must be verified by SMS code (Step 3).
- **Download my data:** a JSON file of the account, verification history, listings, requests, bookings, payments, payouts, dispute messages written and notifications. Limited to 5 downloads an hour.
- **Close my account:** needs the password and typing "CLOSE". Refused while a booking, payout or dispute is still in progress. It:
  - withdraws open requests, and the other people are notified;
  - unpublishes listings and **deletes listing photos**;
  - **removes name, email, mobile, display name and verification status**;
  - randomises the password and signs out everywhere.

  Booking, payment, refund, payout, ledger, dispute and audit records are **kept, linked to an anonymous "Closed account"**, for the periods below.

## Suggested retention periods (to confirm with a solicitor)

| Record | Keep for | Why |
|---|---|---|
| Payments, refunds, payouts, ledger, booking records | 6 years after the end of the financial year | HMRC / Companies Act accounting records |
| Disputes, evidence, chargebacks | 6 years after resolution | Possible legal claims (Limitation Act 1980) |
| Audit log | 6 years | Accountability for admin actions |
| Identity check status and reference | While the account is open, plus 6 years | Fraud prevention; the provider's own retention applies to documents |
| Application logs | 30–90 days | Security and debugging |
| Backups | 14–35 days (rolling) | Disaster recovery; deleted data disappears from backups as they roll over |
| Unverified sign-ups with no activity | Suggest deleting after 12 months | Data minimisation |
| Marketing consent | Until withdrawn | The opt-in timestamp is the record of consent |

Automatic deletion at the end of these periods is **not built yet**. Once the periods are agreed, it's a scheduled
job on top of what exists.

## Still to do before launch
- A privacy policy and cookie notice on the site. Only a session cookie is used, which is strictly necessary, so no cookie banner is needed for it.
- Register with the ICO (data protection fee).
- Data processing agreements with Stripe, Twilio, the email provider, the identity provider and the hosting company.
- A process for requests that arrive by email (access, correction, deletion): admins can use the same export and closure tools.

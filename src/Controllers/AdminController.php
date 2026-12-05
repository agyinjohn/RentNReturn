<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Booking\BookingService;
use App\Booking\Money;
use App\Controller;
use App\Database;
use App\Disputes\DisputeException;
use App\Payments\PaymentException;
use App\Verification\IdentityVerification;

/**
 * Admin area (role "admin" only; everyone else gets 404 from the router).
 * Admins act only through fixed actions that run the normal business rules — there is no free-form editing of
 * statuses or money — and every action needs a reason and is written to the audit log with before/after state.
 */
class AdminController extends Controller
{
    public function overview(array $params = []): void
    {
        $pdo = Database::get($this->config);
        $count = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
        $stats = [
            'Open disputes' => $count("SELECT COUNT(*) FROM disputes WHERE status = 'open'"),
            'Failed refunds' => $count("SELECT COUNT(*) FROM refunds WHERE status = 'failed'"),
            'Payouts held or failed' => $count("SELECT COUNT(*) FROM payouts WHERE status IN ('held', 'failed')"),
            'Failed webhooks' => $count("SELECT COUNT(*) FROM webhook_events WHERE status = 'failed'"),
            'Bookings awaiting payment' => $count("SELECT COUNT(*) FROM bookings WHERE status = 'approved_awaiting_payment'"),
            'Suspended accounts' => $count('SELECT COUNT(*) FROM users WHERE suspended_at IS NOT NULL'),
        ];
        $openDisputes = $pdo->query("
            SELECT d.id, d.source, d.reason, d.created_at, l.title FROM disputes d
            JOIN bookings b ON b.id = d.booking_id JOIN listings l ON l.id = b.listing_id
            WHERE d.status = 'open' ORDER BY d.id LIMIT 20
        ")->fetchAll();
        $failedRefunds = $pdo->query("SELECT r.*, b.rental_request_id FROM refunds r JOIN bookings b ON b.id = r.booking_id WHERE r.status = 'failed' ORDER BY r.id DESC LIMIT 20")->fetchAll();
        $problemPayouts = $pdo->query("SELECT po.*, b.rental_request_id FROM payouts po JOIN bookings b ON b.id = po.booking_id WHERE po.status IN ('held', 'failed') ORDER BY po.id DESC LIMIT 20")->fetchAll();
        $failedWebhooks = $pdo->query("SELECT * FROM webhook_events WHERE status = 'failed' ORDER BY id DESC LIMIT 20")->fetchAll();
        $this->view('index', compact('stats', 'openDisputes', 'failedRefunds', 'problemPayouts', 'failedWebhooks'));
    }

    // ---------------------------------------------------------------- users

    public function users(array $params = []): void
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        $stmt = Database::get($this->config)->prepare('
            SELECT id, email, name, display_name, role, email_verified_at, phone_verified_at, identity_verified_at, suspended_at, created_at
            FROM users WHERE ? = \'\' OR email LIKE ? OR name LIKE ? OR display_name LIKE ? ORDER BY id DESC LIMIT 100
        ');
        $like = '%' . $q . '%';
        $stmt->execute([$q, $like, $like, $like]);
        $users = $stmt->fetchAll();
        $this->view('users', compact('users', 'q'));
    }

    public function user(array $params): void
    {
        $pdo = Database::get($this->config);
        $person = $this->findUser((int) ($params['id'] ?? 0));
        if ($person === null) {
            $this->notFound();
            return;
        }
        $verifications = $pdo->prepare('SELECT * FROM user_verifications WHERE user_id = ? ORDER BY id DESC');
        $verifications->execute([$person['id']]);
        $verifications = $verifications->fetchAll();
        $listings = $pdo->prepare('SELECT id, slug, title, published, price_daily_pence FROM listings WHERE user_id = ? ORDER BY id DESC');
        $listings->execute([$person['id']]);
        $listings = $listings->fetchAll();
        $bookings = $pdo->prepare('SELECT b.id, b.rental_request_id, b.status, b.start_date, b.end_date, b.total_pence, l.title, IF(b.owner_id = ?, \'owner\', \'renter\') AS role
            FROM bookings b JOIN listings l ON l.id = b.listing_id WHERE b.owner_id = ? OR b.renter_id = ? ORDER BY b.id DESC LIMIT 50');
        $bookings->execute([$person['id'], $person['id'], $person['id']]);
        $bookings = $bookings->fetchAll();
        $audit = $this->audit()->forEntity('user', (int) $person['id']);
        $this->view('user', compact('person', 'verifications', 'listings', 'bookings', 'audit'));
    }

    public function suspend(array $params): void
    {
        $this->userAction($params, 'user.suspend', function (array $person, string $reason): ?string {
            if ($person['role'] === 'admin') {
                return 'Admins cannot be suspended here; remove the admin role first (bin/admin.php).';
            }
            // Bumping session_version signs them out everywhere at once.
            Database::get($this->config)->prepare('UPDATE users SET suspended_at = UTC_TIMESTAMP(), suspension_reason = ?, session_version = session_version + 1 WHERE id = ? AND suspended_at IS NULL')
                ->execute([$reason, $person['id']]);
            return null;
        });
    }

    public function unsuspend(array $params): void
    {
        $this->userAction($params, 'user.unsuspend', function (array $person, string $reason): ?string {
            Database::get($this->config)->prepare('UPDATE users SET suspended_at = NULL, suspension_reason = NULL WHERE id = ?')->execute([$person['id']]);
            return null;
        });
    }

    public function withdrawIdentity(array $params): void
    {
        $this->userAction($params, 'user.identity_withdraw', function (array $person, string $reason): ?string {
            if ($person['identity_verified_at'] === null) {
                return 'This user has no identity verification to withdraw.';
            }
            $identity = new IdentityVerification(Database::get($this->config), IdentityVerification::providerFromConfig($this->config));
            // Short actor for the verification history; the full admin label goes in the audit log.
            $identity->withdraw((int) $person['id'], 'admin:' . Auth::user($this->config)['id'], $reason);
            return null;
        });
    }

    // ---------------------------------------------------------------- listings

    public function listings(array $params = []): void
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        $stmt = Database::get($this->config)->prepare('
            SELECT l.id, l.slug, l.title, l.published, l.price_daily_pence, l.created_at, u.id AS owner_id, u.email AS owner_email,
                   (SELECT COUNT(*) FROM listing_images i WHERE i.listing_id = l.id) AS photos
            FROM listings l JOIN users u ON u.id = l.user_id
            WHERE ? = \'\' OR l.title LIKE ? OR u.email LIKE ? ORDER BY l.id DESC LIMIT 100
        ');
        $like = '%' . $q . '%';
        $stmt->execute([$q, $like, $like]);
        $listings = $stmt->fetchAll();
        $this->view('listings', compact('listings', 'q'));
    }

    public function unpublishListing(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $reason = $this->reason();
        $pdo = Database::get($this->config);
        $stmt = $pdo->prepare('SELECT id, title, published FROM listings WHERE id = ?');
        $stmt->execute([$id]);
        $listing = $stmt->fetch();
        if (!$listing || $reason === null) {
            $_SESSION['admin_error'] = $listing ? 'A reason is required.' : 'Listing not found.';
        } else {
            $pdo->prepare('UPDATE listings SET published = 0 WHERE id = ?')->execute([$id]);
            $this->audit()->record((int) Auth::user($this->config)['id'], $this->adminLabel(), 'listing.unpublish', 'listing', $id, $reason,
                ['published' => (int) $listing['published']], ['published' => 0], $this->clientIp());
            $_SESSION['admin_success'] = 'Listing unpublished.';
        }
        $this->redirect('/admin/listings');
    }

    // ---------------------------------------------------------------- bookings and money

    public function bookingList(array $params = []): void
    {
        $status = (string) ($_GET['status'] ?? '');
        $stmt = Database::get($this->config)->prepare('
            SELECT b.id, b.rental_request_id, b.status, b.start_date, b.end_date, b.total_pence, b.created_at, l.title,
                   ro.email AS renter_email, oo.email AS owner_email,
                   (SELECT status FROM payments p WHERE p.booking_id = b.id ORDER BY p.id DESC LIMIT 1) AS payment_status,
                   (SELECT status FROM payouts po WHERE po.booking_id = b.id) AS payout_status
            FROM bookings b JOIN listings l ON l.id = b.listing_id JOIN users ro ON ro.id = b.renter_id JOIN users oo ON oo.id = b.owner_id
            WHERE ? = \'\' OR b.status = ? ORDER BY b.id DESC LIMIT 100
        ');
        $stmt->execute([$status, $status]);
        $bookings = $stmt->fetchAll();
        $this->view('bookings', compact('bookings', 'status'));
    }

    public function booking(array $params): void
    {
        $pdo = Database::get($this->config);
        $id = (int) ($params['id'] ?? 0);
        $stmt = $pdo->prepare('
            SELECT b.*, l.title, l.slug, ro.email AS renter_email, ro.name AS renter_name, oo.email AS owner_email, oo.name AS owner_name
            FROM bookings b JOIN listings l ON l.id = b.listing_id JOIN users ro ON ro.id = b.renter_id JOIN users oo ON oo.id = b.owner_id WHERE b.id = ?
        ');
        $stmt->execute([$id]);
        $booking = $stmt->fetch();
        if (!$booking) {
            $this->notFound();
            return;
        }
        $timeline = $this->bookings()->timeline((int) $booking['rental_request_id']);
        $payments = $pdo->prepare('SELECT * FROM payments WHERE booking_id = ? ORDER BY id');
        $payments->execute([$id]);
        $payments = $payments->fetchAll();
        $refunds = $pdo->prepare('SELECT * FROM refunds WHERE booking_id = ? ORDER BY id');
        $refunds->execute([$id]);
        $refunds = $refunds->fetchAll();
        $payout = $pdo->prepare('SELECT * FROM payouts WHERE booking_id = ?');
        $payout->execute([$id]);
        $payout = $payout->fetch() ?: null;
        $ledger = $pdo->prepare('SELECT * FROM payment_ledger WHERE booking_id = ? ORDER BY id');
        $ledger->execute([$id]);
        $ledger = $ledger->fetchAll();
        $disputes = $pdo->prepare('SELECT * FROM disputes WHERE booking_id = ? ORDER BY id');
        $disputes->execute([$id]);
        $disputes = $disputes->fetchAll();
        $audit = $this->audit()->forEntity('booking', $id);
        $paid = $this->payments()->paidPayment($id);
        $refundable = $paid ? (int) $paid['amount_pence'] - (int) $paid['refunded_pence'] : 0;
        $this->view('booking', compact('booking', 'timeline', 'payments', 'refunds', 'payout', 'ledger', 'disputes', 'audit', 'refundable', 'paid'));
    }

    public function refund(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $reason = $this->reason();
        $pence = Money::parsePounds((string) ($_POST['amount'] ?? ''));
        $paid = $this->payments()->paidPayment($id);
        if ($reason === null || $pence === null || $pence <= 0) {
            $_SESSION['admin_error'] = 'Enter an amount (e.g. 15.00) and a reason.';
        } elseif ($paid === null) {
            $_SESSION['admin_error'] = 'There is no payment to refund for this booking.';
        } else {
            $before = ['refunded_pence' => (int) $paid['refunded_pence'], 'payment_status' => $paid['status']];
            try {
                $refundId = $this->payments()->refund((int) $paid['id'], $pence, $reason, 'admin:' . Auth::user($this->config)['id']);
                $after = $this->payments()->paidPayment($id);
                $this->audit()->record((int) Auth::user($this->config)['id'], $this->adminLabel(), 'booking.refund', 'booking', $id, $reason, $before,
                    ['refund_id' => $refundId, 'amount_pence' => $pence, 'refunded_pence' => (int) $after['refunded_pence'], 'payment_status' => $after['status']], $this->clientIp());
                $_SESSION['admin_success'] = 'Refund of ' . Money::format($pence) . ' submitted.';
            } catch (PaymentException $e) {
                $this->audit()->record((int) Auth::user($this->config)['id'], $this->adminLabel(), 'booking.refund_failed', 'booking', $id, $reason, $before, ['amount_pence' => $pence, 'error' => $e->getMessage()], $this->clientIp());
                $_SESSION['admin_error'] = $e->getMessage();
            }
        }
        $this->redirect('/admin/bookings/' . $id);
    }

    public function retryPayout(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $reason = $this->reason();
        if ($reason === null) {
            $_SESSION['admin_error'] = 'A reason is required.';
        } else {
            $before = $this->payments()->summary($id)['payout'];
            $result = $this->payments()->releasePayout($id);
            $this->audit()->record((int) Auth::user($this->config)['id'], $this->adminLabel(), 'booking.payout_retry', 'booking', $id, $reason,
                ['payout_status' => $before['status'] ?? null], ['result' => $result], $this->clientIp());
            $_SESSION['admin_success'] = 'Payout: ' . str_replace('_', ' ', $result) . '.';
        }
        $this->redirect('/admin/bookings/' . $id);
    }

    // ---------------------------------------------------------------- disputes

    public function disputeList(array $params = []): void
    {
        $status = (string) ($_GET['status'] ?? 'open');
        $stmt = Database::get($this->config)->prepare('
            SELECT d.*, b.rental_request_id, l.title FROM disputes d JOIN bookings b ON b.id = d.booking_id JOIN listings l ON l.id = b.listing_id
            WHERE ? = \'all\' OR d.status = ? ORDER BY d.id DESC LIMIT 100
        ');
        $stmt->execute([$status, $status]);
        $disputeRows = $stmt->fetchAll();
        $this->view('disputes', ['disputeRows' => $disputeRows, 'status' => $status]);
    }

    public function resolveDispute(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $user = Auth::user($this->config);
        $amount = trim((string) ($_POST['amount'] ?? ''));
        try {
            $this->disputes()->resolve((int) $user['id'], $this->adminLabel(), $id, (string) ($_POST['decision'] ?? ''),
                $amount === '' ? null : Money::parsePounds($amount), (string) ($_POST['note'] ?? ''), $this->clientIp());
            $_SESSION['dispute_success'] = 'Dispute resolved.';
        } catch (DisputeException | PaymentException $e) {
            $_SESSION['dispute_error'] = $e->getMessage();
        }
        $this->redirect('/disputes/' . $id);
    }

    // ---------------------------------------------------------------- audit

    public function auditLog(array $params = []): void
    {
        $entries = $this->audit()->recent(200);
        $this->view('audit', compact('entries'));
    }

    // ---------------------------------------------------------------- helpers

    private function view(string $template, array $data): void
    {
        $user = Auth::user($this->config);
        $success = $_SESSION['admin_success'] ?? null;
        $error = $_SESSION['admin_error'] ?? null;
        unset($_SESSION['admin_success'], $_SESSION['admin_error']);
        extract($data, EXTR_SKIP);
        include $this->config['base_path'] . '/templates/admin/' . $template . '.php';
    }

    /** Required reason for any change, from the form. */
    private function reason(): ?string
    {
        $reason = trim((string) ($_POST['reason'] ?? ''));
        return mb_strlen($reason) >= 5 ? mb_substr($reason, 0, 500) : null;
    }

    private function adminLabel(): string
    {
        $user = Auth::user($this->config);
        return 'admin:' . $user['id'] . ' ' . $user['email'];
    }

    private function findUser(int $id): ?array
    {
        $stmt = Database::get($this->config)->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /** Run an audited action on a user. $fn returns an error message, or null on success. */
    private function userAction(array $params, string $action, callable $fn): void
    {
        $id = (int) ($params['id'] ?? 0);
        $person = $this->findUser($id);
        $reason = $this->reason();
        if ($person === null || $reason === null) {
            $_SESSION['admin_error'] = $person ? 'A reason is required (at least 5 characters).' : 'User not found.';
            $this->redirect('/admin/users/' . $id);
            return;
        }
        $state = static fn (array $u): array => ['suspended_at' => $u['suspended_at'], 'identity_verified_at' => $u['identity_verified_at'], 'role' => $u['role']];
        $error = $fn($person, $reason);
        if ($error !== null) {
            $_SESSION['admin_error'] = $error;
        } else {
            $this->audit()->record((int) Auth::user($this->config)['id'], $this->adminLabel(), $action, 'user', $id, $reason, $state($person), $state($this->findUser($id)), $this->clientIp());
            $_SESSION['admin_success'] = 'Done.';
        }
        $this->redirect('/admin/users/' . $id);
    }

    private function notFound(): void
    {
        http_response_code(404);
        $currentUser = Auth::user($this->config);
        include $this->config['base_path'] . '/templates/404.php';
    }
}

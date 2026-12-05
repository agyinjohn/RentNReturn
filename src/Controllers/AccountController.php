<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Booking\BookingException;
use App\Booking\BookingStatus;
use App\Controller;
use App\Database;
use App\Logger;
use App\UserTokens;

/** Notification preferences, email change (re-verified), personal data export and account closure. */
class AccountController extends Controller
{
    public const EMAIL_CHANGE = 'email_change';

    /** Optional messages only: booking emails are always sent because they are needed to run a booking. */
    public function notifications(array $params = []): void
    {
        $user = Auth::user($this->config);
        $sms = !empty($_POST['notify_sms']) && $user['phone_verified_at'] !== null ? 1 : 0;
        $marketing = !empty($_POST['marketing']);
        Database::get($this->config)->prepare('UPDATE users SET notify_sms = ?, marketing_opt_in_at = IF(?, COALESCE(marketing_opt_in_at, UTC_TIMESTAMP()), NULL) WHERE id = ?')
            ->execute([$sms, $marketing ? 1 : 0, $user['id']]);
        $_SESSION['profile_success'] = 'Message preferences saved.';
        $this->redirect('/profile');
    }

    /** Step 1 of changing email: confirm the password, then a link goes to the NEW address. */
    public function requestEmailChange(array $params = []): void
    {
        $user = Auth::user($this->config);
        $pdo = Database::get($this->config);
        $new = strtolower(trim((string) ($_POST['new_email'] ?? '')));
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$user['id']]);
        $error = match (true) {
            !password_verify((string) ($_POST['password'] ?? ''), (string) $stmt->fetchColumn()) => 'Your current password is not right.',
            !filter_var($new, FILTER_VALIDATE_EMAIL) => 'Please enter a valid email address.',
            $new === strtolower($user['email']) => 'That is already your email address.',
            default => null,
        };
        [$max, $window] = $this->config['rate_limits']['verify_resend_user'];
        if ($error === null && !$this->rateLimiter()->attempt('email_change:user:' . $user['id'], $max, $window)) {
            $error = 'You have asked for several links recently. Please try again in an hour.';
        }
        if ($error !== null) {
            $_SESSION['profile_error'] = $error;
            $this->redirect('/profile');
            return;
        }
        $taken = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $taken->execute([$new]);
        // Same response whether or not the address is already in use, so this cannot be used to find accounts.
        if ($taken->fetch() === false) {
            $pdo->prepare('UPDATE users SET pending_email = ? WHERE id = ?')->execute([$new, $user['id']]);
            $token = $this->tokens()->issue((int) $user['id'], self::EMAIL_CHANGE, $this->config['tokens']['email_verify_ttl']);
            $this->mailer()->send($new, 'verify_new_email', ['name' => $user['name'], 'link' => $this->config['url'] . '/profile/email/confirm?token=' . $token]);
        }
        $_SESSION['profile_success'] = "We've sent a link to {$new}. Your email changes once you click it. Until then, keep using your current address.";
        $this->redirect('/profile');
    }

    /** Step 2: the link from the new inbox. The old address is told, and other sessions are signed out. */
    public function confirmEmailChange(array $params = []): void
    {
        $userId = $this->tokens()->consume((string) ($_GET['token'] ?? ''), self::EMAIL_CHANGE);
        $pdo = Database::get($this->config);
        $user = null;
        if ($userId !== null) {
            $stmt = $pdo->prepare('SELECT id, email, name, pending_email FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $user = $stmt->fetch();
        }
        if (!$user || !$user['pending_email']) {
            $_SESSION['auth_error'] = 'That link is invalid or has expired. Please request a new one from your profile.';
            $this->redirect('/login');
            return;
        }
        try {
            $pdo->prepare('UPDATE users SET email = pending_email, pending_email = NULL, email_verified_at = UTC_TIMESTAMP(), session_version = session_version + 1 WHERE id = ?')
                ->execute([$user['id']]);
        } catch (\PDOException $e) {
            $pdo->prepare('UPDATE users SET pending_email = NULL WHERE id = ?')->execute([$user['id']]);
            $_SESSION['auth_error'] = 'That email address is now used by another account.';
            $this->redirect('/login');
            return;
        }
        $this->mailer()->send($user['email'], 'notification', ['name' => $user['name'], 'subjectLine' => 'Your RentNReturn email address was changed',
            'message' => 'The email address on your RentNReturn account was changed to ' . $user['pending_email'] . '. If you did not do this, contact support immediately.',
            'link' => $this->config['url'] . '/forgot-password']);
        Logger::info('Email address changed', ['user_id' => (int) $user['id']]);
        if (session_status() === PHP_SESSION_ACTIVE) {
            Auth::logout();
            Auth::init($this->config);
        }
        $_SESSION['auth_notice'] = 'Your email address has been changed. Please log in with your new address.';
        $this->redirect('/login');
    }

    /** Everything RentNReturn holds about the user, as a JSON file (UK GDPR right of access / portability). */
    public function export(array $params = []): void
    {
        $user = Auth::user($this->config);
        if (!$this->rateLimiter()->attempt('export:user:' . $user['id'], 5, 3600)) {
            $_SESSION['profile_error'] = 'You have downloaded your data several times recently. Please try again later.';
            $this->redirect('/profile');
            return;
        }
        $pdo = Database::get($this->config);
        $all = static function (string $sql, array $args) use ($pdo): array {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($args);
            return $stmt->fetchAll();
        };
        $id = (int) $user['id'];
        $data = [
            'exported_at' => gmdate('c'),
            'account' => $all('SELECT id, email, name, display_name, phone, contact_preference, notify_sms, marketing_opt_in_at, email_verified_at, phone_verified_at, identity_verified_at, created_at FROM users WHERE id = ?', [$id])[0] ?? [],
            'verification_history' => $all('SELECT type, provider, status, detail, verified_at, failed_at, created_at FROM user_verifications WHERE user_id = ?', [$id]),
            'listings' => $all('SELECT id, title, category, item_condition, price_daily_pence, final_description, available_from, available_until, published, created_at FROM listings WHERE user_id = ?', [$id]),
            'rental_requests_as_renter' => $all('SELECT id, listing_id, start_date, end_date, message, status, total_pence, created_at FROM rental_requests WHERE renter_id = ?', [$id]),
            'bookings' => $all('SELECT id, listing_id, IF(owner_id = ?, \'owner\', \'renter\') AS my_role, start_date, end_date, status, total_pence, created_at FROM bookings WHERE owner_id = ? OR renter_id = ?', [$id, $id, $id]),
            'payments_made' => $all('SELECT p.id, p.booking_id, p.amount_pence, p.refunded_pence, p.status, p.payment_method, p.card_brand, p.card_last4, p.paid_at FROM payments p JOIN bookings b ON b.id = p.booking_id WHERE b.renter_id = ?', [$id]),
            'payouts_received' => $all('SELECT booking_id, amount_pence, status, released_at FROM payouts WHERE owner_id = ?', [$id]),
            'dispute_messages_written' => $all('SELECT dispute_id, body, created_at FROM dispute_messages WHERE author_user_id = ?', [$id]),
            'notifications' => $all('SELECT channel, type, status, created_at, sent_at FROM notifications WHERE user_id = ?', [$id]),
        ];
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="rentnreturn-my-data-' . gmdate('Y-m-d') . '.json"');
        header('Cache-Control: private, no-store');
        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Close the account. Refused while anything is still in progress (bookings, payouts, disputes). Personal details
     * and listing photos are removed; booking, payment, dispute and audit records are kept (anonymised) because the
     * law requires them — see docs/PRIVACY_AND_RETENTION.md.
     */
    public function close(array $params = []): void
    {
        $user = Auth::user($this->config);
        $id = (int) $user['id'];
        $pdo = Database::get($this->config);
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$id]);
        if (!password_verify((string) ($_POST['password'] ?? ''), (string) $stmt->fetchColumn()) || ($_POST['confirm'] ?? '') !== 'CLOSE') {
            $_SESSION['profile_error'] = 'To close your account, type CLOSE and enter your password.';
            $this->redirect('/profile');
            return;
        }
        $blocking = "'" . implode("','", BookingStatus::BLOCKING) . "'";
        $active = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE (owner_id = ? OR renter_id = ?) AND status IN ({$blocking})");
        $active->execute([$id, $id]);
        $payouts = $pdo->prepare("SELECT COUNT(*) FROM payouts WHERE owner_id = ? AND status IN ('pending', 'held', 'awaiting_owner_account', 'failed', 'processing')");
        $payouts->execute([$id]);
        $disputes = $pdo->prepare("SELECT COUNT(*) FROM disputes d JOIN bookings b ON b.id = d.booking_id WHERE d.status = 'open' AND (b.owner_id = ? OR b.renter_id = ?)");
        $disputes->execute([$id, $id]);
        if ((int) $active->fetchColumn() + (int) $payouts->fetchColumn() + (int) $disputes->fetchColumn() > 0) {
            $_SESSION['profile_error'] = 'You still have bookings, payouts or disputes in progress. Please finish or cancel them first, then close your account.';
            $this->redirect('/profile');
            return;
        }

        // Withdraw open requests (yours, and ones on your listings) so the other people are told.
        $bookings = $this->bookings();
        $pending = $pdo->prepare("SELECT r.id, r.renter_id, l.user_id AS owner_id FROM rental_requests r JOIN listings l ON l.id = r.listing_id WHERE r.status = 'pending' AND (r.renter_id = ? OR l.user_id = ?)");
        $pending->execute([$id, $id]);
        foreach ($pending->fetchAll() as $req) {
            try {
                (int) $req['renter_id'] === $id ? $bookings->cancelRequest($id, (int) $req['id']) : $bookings->decline($id, (int) $req['id']);
            } catch (BookingException) {
                // Already answered in the meantime.
            }
        }

        $photos = $pdo->prepare('SELECT i.id, i.file_path FROM listing_images i JOIN listings l ON l.id = i.listing_id WHERE l.user_id = ?');
        $photos->execute([$id]);
        foreach ($photos->fetchAll() as $photo) {
            @unlink($this->config['base_path'] . '/public/' . $photo['file_path']);
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE i FROM listing_images i JOIN listings l ON l.id = i.listing_id WHERE l.user_id = ?')->execute([$id]);
            $pdo->prepare('UPDATE listings SET published = 0 WHERE user_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM phone_verifications WHERE user_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM user_tokens WHERE user_id = ?')->execute([$id]);
            $pdo->prepare("DELETE FROM notifications WHERE user_id = ? AND status = 'pending'")->execute([$id]);
            $pdo->prepare('
                UPDATE users SET email = ?, pending_email = NULL, name = \'Closed account\', display_name = NULL, phone = NULL,
                    email_verified_at = NULL, phone_verified_at = NULL, identity_verified_at = NULL, notify_sms = 0, marketing_opt_in_at = NULL,
                    password_hash = ?, session_version = session_version + 1, closed_at = UTC_TIMESTAMP()
                WHERE id = ?
            ')->execute(['closed-' . $id . '@closed.invalid', password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $id]);
            $this->audit()->record($id, 'self:' . $id, 'user.close', 'user', $id, 'Closed by the account holder', ['closed_at' => null], ['closed_at' => gmdate('Y-m-d H:i:s')], $this->clientIp());
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Logger::info('Account closed', ['user_id' => $id]);
        Auth::logout();
        Auth::init($this->config);
        $_SESSION['auth_notice'] = 'Your account has been closed and your personal details removed. Thank you for using RentNReturn.';
        $this->redirect('/login');
    }
}

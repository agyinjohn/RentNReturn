<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Booking\BookingStatus;
use App\Booking\Money;
use App\Logger;
use App\Mail\Mailer;
use App\Sms\SmsSender;
use PDO;

/**
 * Transactional notifications through an outbox table.
 *
 * queue()/bookingEvent() only INSERT rows, inside the same transaction as the change they report, so a message is
 * never lost and never sent for a change that was rolled back. deliverPending() sends them just after the request
 * finishes (and bin/cleanup.php retries failures). Booking emails are always sent — they are needed to run a booking;
 * texts are optional (notify_sms) and only go to a verified mobile.
 */
final class Notifier
{
    /** Rows queued during this request (the front controller delivers them after the response). */
    public static int $queued = 0;

    private const SMS_TYPES = ['request_approved', 'booking_confirmed'];

    public function __construct(private PDO $pdo, private array $config)
    {
    }

    /** Decide who hears about a booking change. Called by BookingService inside its transaction. */
    public function bookingEvent(int $requestId, ?string $from, string $to, string $actorRole): void
    {
        $stmt = $this->pdo->prepare('SELECT r.renter_id, l.user_id AS owner_id FROM rental_requests r JOIN listings l ON l.id = r.listing_id WHERE r.id = ?');
        $stmt->execute([$requestId]);
        $p = $stmt->fetch();
        if (!$p) {
            return;
        }
        $renter = (int) $p['renter_id'];
        $owner = (int) $p['owner_id'];
        $other = static fn (string $role): array => match ($role) {
            'renter' => [$owner],
            'owner' => [$renter],
            default => [$renter, $owner],
        };
        $send = function (array $userIds, string $type) use ($requestId): void {
            foreach ($userIds as $userId) {
                $this->queue($userId, $type, $requestId);
            }
        };
        match (true) {
            $to === 'requested' => $send([$owner], 'request_received'),
            $to === BookingStatus::AWAITING_PAYMENT => $send([$renter], 'request_approved'),
            $to === 'declined' => $send([$renter], 'request_declined'),
            $to === 'cancelled' && $from === 'pending' => $send([$owner], 'request_cancelled'),
            $to === 'expired' && $from === 'pending' => $send([$renter], 'request_expired'),
            $to === BookingStatus::EXPIRED => $send([$renter, $owner], 'booking_expired'),
            $from === BookingStatus::DISPUTED => $send([$renter, $owner], 'dispute_resolved'),
            $to === BookingStatus::CANCELLED => $send($other($actorRole), 'booking_cancelled'),
            $to === BookingStatus::CONFIRMED => [$send([$renter], 'booking_confirmed'), $send([$owner], 'booking_confirmed_owner')],
            $to === BookingStatus::HANDOVER_READY => $send([$renter], 'handover_ready'),
            $to === BookingStatus::IN_RENTAL => $send($other($actorRole), 'handed_over'),
            $to === BookingStatus::RETURN_PENDING => $send([$owner], 'item_returned'),
            $to === BookingStatus::COMPLETED => $send([$renter], 'rental_completed'),
            $to === BookingStatus::DISPUTED => $send($other($actorRole), 'dispute_opened'),
            default => null,
        };
    }

    /** Add one notification (and a text too, for urgent types, if the user opted in and has a verified mobile). */
    public function queue(int $userId, string $type, ?int $requestId, array $data = []): void
    {
        $insert = $this->pdo->prepare('INSERT INTO notifications (user_id, channel, type, rental_request_id, data) VALUES (?, ?, ?, ?, ?)');
        $insert->execute([$userId, 'email', $type, $requestId, $data ? json_encode($data) : null]);
        self::$queued++;
        if (in_array($type, self::SMS_TYPES, true)) {
            $stmt = $this->pdo->prepare('SELECT notify_sms, phone_verified_at FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $u = $stmt->fetch();
            if ($u && (int) $u['notify_sms'] && $u['phone_verified_at'] !== null) {
                $insert->execute([$userId, 'sms', $type, $requestId, $data ? json_encode($data) : null]);
                self::$queued++;
            }
        }
    }

    /** Send queued notifications. Safe to run concurrently: each row is claimed before it is sent. */
    public function deliverPending(Mailer $mailer, SmsSender $sms, int $limit = 50): int
    {
        $token = bin2hex(random_bytes(8));
        $this->pdo->prepare("UPDATE notifications SET status = 'sending', claim_token = ? WHERE status = 'pending' ORDER BY id LIMIT " . max(1, $limit))->execute([$token]);
        $stmt = $this->pdo->prepare("SELECT n.*, u.email, u.name, u.display_name, u.phone, u.closed_at FROM notifications n JOIN users u ON u.id = n.user_id WHERE n.claim_token = ? AND n.status = 'sending' ORDER BY n.id");
        $stmt->execute([$token]);
        $sent = 0;
        foreach ($stmt->fetchAll() as $row) {
            if ($row['closed_at'] !== null) {
                $this->finish((int) $row['id'], 'skipped', 'Account closed');
                continue;
            }
            [$subject, $body, $text] = $this->render($row);
            $ok = $row['channel'] === 'sms'
                ? ($row['phone'] ? $sms->send($row['phone'], $text) : false)
                : $mailer->send($row['email'], 'notification', ['name' => \App\Verification\TrustBadge::publicName($row), 'subjectLine' => $subject, 'message' => $body,
                    'link' => $row['rental_request_id'] ? $this->config['url'] . '/rentals/' . $row['rental_request_id'] : $this->config['url']]);
            if ($ok) {
                $this->finish((int) $row['id'], 'sent', null);
                $sent++;
            } else {
                $attempts = (int) $row['attempts'] + 1;
                $this->pdo->prepare('UPDATE notifications SET status = ?, attempts = ?, last_error = ?, claim_token = NULL WHERE id = ?')
                    ->execute([$attempts >= 5 ? 'failed' : 'pending', $attempts, 'Delivery failed (attempt ' . $attempts . ')', $row['id']]);
            }
        }
        return $sent;
    }

    private function finish(int $id, string $status, ?string $error): void
    {
        $this->pdo->prepare('UPDATE notifications SET status = ?, last_error = ?, sent_at = UTC_TIMESTAMP(), claim_token = NULL WHERE id = ?')->execute([$status, $error, $id]);
    }

    /** @return array{0: string, 1: string, 2: string} subject, email body, SMS text */
    private function render(array $row): array
    {
        $r = null;
        if ($row['rental_request_id']) {
            $stmt = $this->pdo->prepare('
                SELECT r.start_date, r.end_date, r.total_pence, l.title, b.payment_due_at
                FROM rental_requests r JOIN listings l ON l.id = r.listing_id LEFT JOIN bookings b ON b.rental_request_id = r.id WHERE r.id = ?
            ');
            $stmt->execute([$row['rental_request_id']]);
            $r = $stmt->fetch() ?: null;
        }
        $data = $row['data'] ? (json_decode($row['data'], true) ?: []) : [];
        $item = $r['title'] ?? 'your rental';
        $dates = $r ? (new \DateTimeImmutable($r['start_date']))->format('j M') . ' – ' . (new \DateTimeImmutable($r['end_date']))->format('j M Y') : '';
        $due = $r && $r['payment_due_at'] ? (new \DateTimeImmutable($r['payment_due_at'], new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/London'))->format('j M Y, H:i') : '';
        $amount = isset($data['amount_pence']) ? Money::format((int) $data['amount_pence']) : '';

        [$subject, $body] = match ($row['type']) {
            'request_received' => ["New rental request: {$item}", "Someone has asked to rent your {$item} for {$dates}. Please accept or decline it."],
            'request_approved' => ["Approved — please pay for {$item}", "Good news: the owner approved your request for {$item} ({$dates}). Please pay by {$due} (UK time) to confirm it, or the dates will be released."],
            'request_declined' => ["Request declined: {$item}", "Sorry — the owner declined your request for {$item} ({$dates}). Have a look for something similar on RentNReturn."],
            'request_cancelled' => ["Request withdrawn: {$item}", "The renter withdrew their request for your {$item} ({$dates})."],
            'request_expired' => ["Request expired: {$item}", "Your request for {$item} ({$dates}) expired because the owner did not answer before the start date."],
            'booking_expired' => ["Booking released: {$item}", "The booking for {$item} ({$dates}) was not paid by its deadline, so the dates have been released."],
            'booking_cancelled' => ["Booking cancelled: {$item}", "The booking for {$item} ({$dates}) has been cancelled. If you had paid, your refund is on its way."],
            'booking_confirmed' => ["Booking confirmed: {$item}", "Payment received — your rental of {$item} for {$dates} is confirmed. Arrange collection with the owner from the booking page."],
            'booking_confirmed_owner' => ["Booking paid: {$item}", "The renter has paid for {$item} ({$dates}). The booking is confirmed; your earnings are sent when the rental is completed."],
            'handover_ready' => ["Ready for collection: {$item}", "The owner has marked {$item} ready for collection ({$dates})."],
            'handed_over' => ["Handed over: {$item}", "{$item} has been handed over. The rental runs {$dates}."],
            'item_returned' => ["Item returned: {$item}", "The renter says {$item} has been returned. Please check it and confirm the return so the rental can be completed."],
            'rental_completed' => ["Rental complete: {$item}", "Thanks for renting {$item} with RentNReturn. The rental is now complete."],
            'dispute_opened' => ["A problem was reported: {$item}", "A problem has been reported on the booking for {$item} ({$dates}). RentNReturn will review it — you can add your side, messages and photos from the booking page."],
            'dispute_resolved' => ["Decision on the reported problem: {$item}", "RentNReturn has made a decision on the problem reported for {$item}. See the details on the booking page."],
            'refund_issued' => ["Refund of {$amount}: {$item}", "We have refunded {$amount} for {$item} to your original payment method. It usually appears within 5–10 working days."],
            'payout_sent' => ["You've been paid {$amount}: {$item}", "We've sent {$amount} for {$item} to your Stripe account; it reaches your bank on Stripe's payout schedule."],
            'email_changed' => ['Your RentNReturn email address was changed', 'The email address on your RentNReturn account was changed to ' . ($data['new_email'] ?? 'a new address') . '. If you did not do this, contact support immediately.'],
            default => ['Update from RentNReturn', 'There is an update on your RentNReturn account.'],
        };
        return [$subject, $body, 'RentNReturn: ' . $subject . '. ' . $this->config['url'] . ($row['rental_request_id'] ? '/rentals/' . $row['rental_request_id'] : '')];
    }

    /** Re-queue failed deliveries that have attempts left (bin/cleanup.php). */
    public function retryFailed(): int
    {
        $stmt = $this->pdo->prepare("UPDATE notifications SET status = 'pending', claim_token = NULL WHERE status = 'sending' AND created_at < UTC_TIMESTAMP() - INTERVAL 10 MINUTE");
        $stmt->execute();
        return $stmt->rowCount();
    }

    /** Send whatever this request queued — called from the front controller after the response is complete. */
    public static function deliverQueued(array $config): void
    {
        if (self::$queued === 0) {
            return;
        }
        try {
            (new self(\App\Database::get($config), $config))->deliverPending(new Mailer($config), new SmsSender($config['sms']), 50);
        } catch (\Throwable $e) {
            Logger::error('Notification delivery failed', ['error' => $e->getMessage()]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Disputes;

use App\Admin\AuditLog;
use App\Booking\BookingService;
use App\Booking\BookingStatus;
use App\Logger;
use App\Payments\PaymentService;
use App\Security;
use PDO;

/**
 * Disputes between renter and owner, and card chargebacks reported by Stripe (kept separate, linked to the booking).
 *
 * Opening a dispute puts the booking "in dispute" and holds the owner's payout. Only an admin resolves it, by one
 * of a fixed set of decisions that go through the normal refund code; every decision is written to the audit log.
 */
final class DisputeService
{
    public const REASONS = [
        'damage' => 'Item damaged',
        'not_returned' => 'Item not returned',
        'not_as_described' => 'Item not as described',
        'no_show' => 'The other person did not turn up',
        'late_return' => 'Item returned late',
        'other' => 'Something else',
    ];

    public const DECISIONS = [
        'no_refund' => 'No refund — owner is paid as normal',
        'refund_partial' => 'Partial refund to the renter',
        'refund_full' => 'Full refund to the renter',
    ];

    public function __construct(
        private PDO $pdo,
        private BookingService $bookings,
        private PaymentService $payments,
        private AuditLog $audit,
        private array $config
    ) {
    }

    // ---------------------------------------------------------------- renter / owner

    /** Renter or owner opens a dispute on a paid booking. Returns the dispute ID. */
    public function open(int $userId, int $requestId, string $reason, string $description, ?int $requestedPence): int
    {
        $rental = $this->bookings->findForUser($requestId, $userId);
        if ($rental === null || $rental['booking_id'] === null) {
            throw new DisputeException('Booking not found.');
        }
        if (!isset(self::REASONS[$reason])) {
            throw new DisputeException('Please choose what the problem is.');
        }
        $description = trim($description);
        if (mb_strlen($description) < 20) {
            throw new DisputeException('Please describe what happened (at least 20 characters).');
        }
        $bookingId = (int) $rental['booking_id'];
        if ($this->openDisputeFor($bookingId) !== null) {
            throw new DisputeException('There is already an open dispute for this booking.');
        }
        $deadline = (new \DateTimeImmutable($rental['end_date'], new \DateTimeZone('Europe/London')))->modify('+' . $this->config['disputes']['window_days'] . ' days');
        if ($rental['booking_status'] === BookingStatus::COMPLETED && new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')) > $deadline->setTime(23, 59, 59)) {
            throw new DisputeException('Disputes must be opened within ' . $this->config['disputes']['window_days'] . ' days of the rental ending.');
        }
        $payment = $this->payments->paidPayment($bookingId);
        $max = $payment ? (int) $payment['amount_pence'] - (int) $payment['refunded_pence'] : 0;
        if ($requestedPence !== null && ($requestedPence < 0 || $requestedPence > $max)) {
            throw new DisputeException('The amount asked for can be at most ' . \App\Booking\Money::format($max) . ' (what was paid).');
        }

        $previous = $this->bookings->markDisputed($bookingId, $userId, $rental['role'], 'Dispute opened: ' . self::REASONS[$reason]);
        if ($previous === null) {
            throw new DisputeException('Only a paid booking can be disputed.');
        }
        $this->pdo->prepare('
            INSERT INTO disputes (booking_id, source, opened_by_user_id, opened_by_role, reason, description, requested_amount_pence, status, booking_status_before)
            VALUES (?, \'user\', ?, ?, ?, ?, ?, \'open\', ?)
        ')->execute([$bookingId, $userId, $rental['role'], $reason, $description, $requestedPence, $previous]);
        $disputeId = (int) $this->pdo->lastInsertId();
        $this->payments->holdPayout($bookingId, 'dispute #' . $disputeId . ' is open');
        Logger::info('Dispute opened', ['dispute_id' => $disputeId, 'booking_id' => $bookingId]);
        return $disputeId;
    }

    /**
     * A dispute as seen by a user: the renter or owner of its booking, or an admin. Adds 'viewer_role'.
     * Returns null for anyone else (callers show "not found").
     */
    public function findForViewer(int $disputeId, int $userId, bool $isAdmin): ?array
    {
        $stmt = $this->pdo->prepare('
            SELECT d.*, b.rental_request_id, b.renter_id, b.owner_id, b.status AS booking_status, b.start_date, b.end_date,
                   l.title AS listing_title
            FROM disputes d JOIN bookings b ON b.id = d.booking_id JOIN listings l ON l.id = b.listing_id
            WHERE d.id = ?
        ');
        $stmt->execute([$disputeId]);
        $dispute = $stmt->fetch();
        if (!$dispute) {
            return null;
        }
        $dispute['viewer_role'] = match (true) {
            $userId === (int) $dispute['renter_id'] => 'renter',
            $userId === (int) $dispute['owner_id'] => 'owner',
            $isAdmin => 'admin',
            default => null,
        };
        return $dispute['viewer_role'] === null ? null : $dispute;
    }

    public function addMessage(array $dispute, int $userId, string $body): void
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 5000) {
            throw new DisputeException('Please write a message (up to 5,000 characters).');
        }
        if ($dispute['status'] !== 'open') {
            throw new DisputeException('This dispute is closed.');
        }
        $this->pdo->prepare('INSERT INTO dispute_messages (dispute_id, author_user_id, author_role, body) VALUES (?, ?, ?, ?)')
            ->execute([$dispute['id'], $userId, $dispute['viewer_role'], $body]);
    }

    /** Store an evidence photo privately (outside the web root). */
    public function addEvidence(array $dispute, int $userId, string $tmpPath, ?string $note): void
    {
        if ($dispute['status'] !== 'open') {
            throw new DisputeException('This dispute is closed.');
        }
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM dispute_evidence WHERE dispute_id = ?');
        $count->execute([$dispute['id']]);
        if ((int) $count->fetchColumn() >= $this->config['disputes']['max_evidence']) {
            throw new DisputeException('This dispute already has the maximum number of photos.');
        }
        $upload = $this->config['upload'];
        $type = is_uploaded_file($tmpPath) ? Security::detectImageType($tmpPath, $upload) : null;
        if ($type === null || filesize($tmpPath) > $upload['max_size_mb'] * 1024 * 1024) {
            throw new DisputeException('Please upload a JPEG, PNG or WebP photo under ' . $upload['max_size_mb'] . ' MB.');
        }
        $dir = $this->config['disputes']['evidence_path'] . '/' . (int) $dispute['id'];
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $name = bin2hex(random_bytes(12)) . '.' . Security::imageExtension($type);
        if (!move_uploaded_file($tmpPath, $dir . '/' . $name)) {
            throw new DisputeException('Could not save the photo. Please try again.');
        }
        $this->pdo->prepare('INSERT INTO dispute_evidence (dispute_id, uploaded_by_user_id, uploader_role, file_path, mime_type, note) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$dispute['id'], $userId, $dispute['viewer_role'], (int) $dispute['id'] . '/' . $name, $type, $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null]);
    }

    /** @return array{messages: array[], evidence: array[]} */
    public function thread(int $disputeId): array
    {
        $m = $this->pdo->prepare('
            SELECT m.*, ' . \App\Verification\TrustBadge::publicNameSql('u') . ' AS author_name
            FROM dispute_messages m LEFT JOIN users u ON u.id = m.author_user_id WHERE m.dispute_id = ? ORDER BY m.id
        ');
        $m->execute([$disputeId]);
        $e = $this->pdo->prepare('SELECT id, uploader_role, mime_type, note, created_at FROM dispute_evidence WHERE dispute_id = ? ORDER BY id');
        $e->execute([$disputeId]);
        return ['messages' => $m->fetchAll(), 'evidence' => $e->fetchAll()];
    }

    /** Absolute path and type of an evidence photo, if it belongs to this dispute. */
    public function evidenceFile(int $disputeId, int $evidenceId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT file_path, mime_type FROM dispute_evidence WHERE id = ? AND dispute_id = ?');
        $stmt->execute([$evidenceId, $disputeId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $base = realpath($this->config['disputes']['evidence_path']);
        $path = realpath($this->config['disputes']['evidence_path'] . '/' . $row['file_path']);
        if ($base === false || $path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return ['path' => $path, 'type' => $row['mime_type']];
    }

    /** @return array[] disputes on the user's bookings (as renter or owner), newest first */
    public function listForUser(int $userId): array
    {
        $stmt = $this->pdo->prepare('
            SELECT d.id, d.status, d.reason, d.source, d.created_at, b.rental_request_id, l.title AS listing_title
            FROM disputes d JOIN bookings b ON b.id = d.booking_id JOIN listings l ON l.id = b.listing_id
            WHERE b.renter_id = ? OR b.owner_id = ? ORDER BY d.id DESC
        ');
        $stmt->execute([$userId, $userId]);
        return $stmt->fetchAll();
    }

    public function openDisputeFor(int $bookingId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM disputes WHERE booking_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$bookingId]);
        return $stmt->fetch() ?: null;
    }

    // ---------------------------------------------------------------- admin

    /**
     * Admin decision on a renter/owner dispute. Refunds go through PaymentService (which also reduces or cancels the
     * owner's payout); the booking leaves "in dispute"; the payout hold is lifted; everything is audit-logged.
     */
    public function resolve(int $adminId, string $adminLabel, int $disputeId, string $decision, ?int $amountPence, string $note, ?string $ip = null): void
    {
        $dispute = $this->findForViewer($disputeId, $adminId, true);
        if ($dispute === null || $dispute['source'] !== 'user') {
            throw new DisputeException('Dispute not found.');
        }
        if ($dispute['status'] !== 'open') {
            throw new DisputeException('This dispute has already been resolved.');
        }
        if (!isset(self::DECISIONS[$decision])) {
            throw new DisputeException('Choose a decision.');
        }
        if (mb_strlen(trim($note)) < 10) {
            throw new DisputeException('Explain the decision (at least 10 characters) — both parties will see it.');
        }
        $bookingId = (int) $dispute['booking_id'];
        $payment = $this->payments->paidPayment($bookingId);
        $refundable = $payment ? (int) $payment['amount_pence'] - (int) $payment['refunded_pence'] : 0;
        $refund = match ($decision) {
            'refund_full' => $refundable,
            'refund_partial' => (int) $amountPence,
            default => 0,
        };
        if ($decision === 'refund_partial' && ($refund <= 0 || $refund >= $refundable)) {
            throw new DisputeException('A partial refund must be more than £0 and less than ' . \App\Booking\Money::format($refundable) . '. Use "full refund" for the whole amount.');
        }
        if ($refund > 0 && $payment === null) {
            throw new DisputeException('There is no payment to refund for this booking.');
        }

        $before = ['dispute_status' => $dispute['status'], 'booking_status' => $dispute['booking_status'], 'refunded_pence' => $payment ? (int) $payment['refunded_pence'] : 0];
        if ($refund > 0) {
            // Throws (and records the failed refund for retry) if Stripe refuses; the dispute then stays open.
            $this->payments->refund((int) $payment['id'], $refund, 'Dispute #' . $disputeId . ' decision', 'admin:' . $adminId);
        }
        $to = $decision === 'refund_full' ? BookingStatus::REFUNDED : ($dispute['booking_status_before'] ?: BookingStatus::COMPLETED);
        $this->bookings->endDispute($bookingId, $to, $adminId, 'admin', 'Dispute resolved: ' . self::DECISIONS[$decision]);
        $this->pdo->prepare("
            UPDATE disputes SET status = 'resolved', decision = ?, resolved_amount_pence = ?, decision_note = ?, resolved_by_user_id = ?, resolved_at = UTC_TIMESTAMP()
            WHERE id = ? AND status = 'open'
        ")->execute([$decision, $refund, trim($note), $adminId, $disputeId]);
        $this->pdo->prepare('INSERT INTO dispute_messages (dispute_id, author_user_id, author_role, body) VALUES (?, ?, \'admin\', ?)')
            ->execute([$disputeId, $adminId, 'Decision: ' . self::DECISIONS[$decision] . ($refund > 0 ? ' (' . \App\Booking\Money::format($refund) . ')' : '') . '. ' . trim($note)]);
        $payout = $decision === 'refund_full' ? 'cancelled' : $this->payments->releaseHold($bookingId);
        $after = ['dispute_status' => 'resolved', 'decision' => $decision, 'refund_pence' => $refund, 'booking_status' => $to, 'payout' => $payout];
        $this->audit->record($adminId, $adminLabel, 'dispute.resolve', 'dispute', $disputeId, trim($note), $before, $after, $ip);
    }

    // ---------------------------------------------------------------- chargebacks (Stripe webhook)

    /** charge.dispute.created: a renter's bank is disputing the card payment. */
    public function recordChargeback(array $stripeDispute): string
    {
        $payment = $this->payments->paymentForStripeIds($stripeDispute['charge'] ?? null, $stripeDispute['payment_intent'] ?? null);
        if ($payment === null) {
            Logger::warning('Chargeback for an unknown payment', ['dispute' => $stripeDispute['id'] ?? null]);
            return 'unknown_payment';
        }
        $bookingId = (int) $payment['booking_id'];
        $insert = $this->pdo->prepare('
            INSERT IGNORE INTO disputes (booking_id, source, opened_by_user_id, opened_by_role, reason, description, requested_amount_pence, status, provider_dispute_id)
            VALUES (?, \'chargeback\', NULL, \'bank\', ?, ?, ?, \'open\', ?)
        ');
        $insert->execute([$bookingId, mb_substr((string) ($stripeDispute['reason'] ?? 'other'), 0, 32),
            'Card chargeback raised by the renter\'s bank (Stripe reason: ' . ($stripeDispute['reason'] ?? 'unknown') . '). Respond in the Stripe dashboard.',
            (int) ($stripeDispute['amount'] ?? 0), (string) $stripeDispute['id']]);
        if ($insert->rowCount() === 0) {
            return 'already_recorded';
        }
        $this->payments->holdPayout($bookingId, 'card chargeback ' . $stripeDispute['id']);
        Logger::error('Card chargeback received — respond in Stripe', ['booking_id' => $bookingId, 'dispute' => $stripeDispute['id']]);
        return 'chargeback_recorded';
    }

    /** charge.dispute.closed: won (money stays) or lost (bank took it back). */
    public function closeChargeback(array $stripeDispute): string
    {
        $stmt = $this->pdo->prepare("SELECT * FROM disputes WHERE source = 'chargeback' AND provider_dispute_id = ?");
        $stmt->execute([$stripeDispute['id'] ?? '']);
        $dispute = $stmt->fetch();
        if (!$dispute) {
            return $this->recordChargeback($stripeDispute) === 'unknown_payment' ? 'unknown_payment' : $this->closeChargeback($stripeDispute);
        }
        if ($dispute['status'] !== 'open') {
            return 'already_closed';
        }
        $won = ($stripeDispute['status'] ?? '') === 'won';
        $this->pdo->prepare("UPDATE disputes SET status = ?, decision = ?, resolved_amount_pence = ?, resolved_at = UTC_TIMESTAMP() WHERE id = ?")
            ->execute([$won ? 'won' : 'lost', $won ? 'chargeback_won' : 'chargeback_lost', $won ? 0 : (int) $dispute['requested_amount_pence'], $dispute['id']]);
        if ($won) {
            $this->payments->releaseHold((int) $dispute['booking_id']);
        } else {
            $payment = $this->payments->paidPayment((int) $dispute['booking_id']);
            if ($payment) {
                $this->payments->recordChargebackLoss($payment, (int) $dispute['requested_amount_pence'], (string) $dispute['provider_dispute_id']);
            }
            // Payout stays held: an admin decides what the owner should receive.
        }
        return $won ? 'chargeback_won' : 'chargeback_lost';
    }
}

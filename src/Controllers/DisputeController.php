<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Booking\BookingStatus;
use App\Booking\Money;
use App\Controller;
use App\Disputes\DisputeException;
use App\Disputes\DisputeService;

/** Renter / owner side of disputes. Admins use the same dispute page, with a decision panel added. */
class DisputeController extends Controller
{
    private const DISPUTABLE = [BookingStatus::CONFIRMED, BookingStatus::HANDOVER_READY, BookingStatus::IN_RENTAL, BookingStatus::RETURN_PENDING, BookingStatus::COMPLETED];

    public function index(array $params = []): void
    {
        $user = Auth::user($this->config);
        $disputes = $this->disputes()->listForUser((int) $user['id']);
        include $this->config['base_path'] . '/templates/disputes/index.php';
    }

    public function newForm(array $params): void
    {
        $user = Auth::user($this->config);
        $rental = $this->bookings()->findForUser((int) ($params['id'] ?? 0), (int) $user['id']);
        if ($rental === null || !in_array($rental['status'], self::DISPUTABLE, true)) {
            $this->notFound($user);
            return;
        }
        $payment = $this->payments()->paidPayment((int) $rental['booking_id']);
        $maxPence = $payment ? (int) $payment['amount_pence'] - (int) $payment['refunded_pence'] : 0;
        $reasons = DisputeService::REASONS;
        $error = $_SESSION['dispute_error'] ?? null;
        unset($_SESSION['dispute_error']);
        include $this->config['base_path'] . '/templates/disputes/new.php';
    }

    public function create(array $params): void
    {
        $user = Auth::user($this->config);
        $requestId = (int) ($params['id'] ?? 0);
        $amount = trim((string) ($_POST['requested_amount'] ?? ''));
        $pence = $amount === '' ? null : Money::parsePounds($amount);
        try {
            if ($amount !== '' && $pence === null) {
                throw new DisputeException('Enter the amount as pounds and pence, e.g. 25.00 — or leave it blank.');
            }
            $id = $this->disputes()->open((int) $user['id'], $requestId, (string) ($_POST['reason'] ?? ''), (string) ($_POST['description'] ?? ''), $pence);
        } catch (DisputeException $e) {
            $_SESSION['dispute_error'] = $e->getMessage();
            $this->redirect('/rentals/' . $requestId . '/dispute');
            return;
        }
        $_SESSION['dispute_success'] = 'Dispute opened. The owner\'s payout is on hold while RentNReturn reviews it. Add photos and messages below.';
        $this->redirect('/disputes/' . $id);
    }

    public function show(array $params): void
    {
        $user = Auth::user($this->config);
        $dispute = $this->disputes()->findForViewer((int) ($params['id'] ?? 0), (int) $user['id'], Auth::isAdmin($user));
        if ($dispute === null) {
            $this->notFound($user);
            return;
        }
        $thread = $this->disputes()->thread((int) $dispute['id']);
        $payment = $this->payments()->paidPayment((int) $dispute['booking_id']);
        $refundable = $payment ? (int) $payment['amount_pence'] - (int) $payment['refunded_pence'] : 0;
        $reasons = DisputeService::REASONS;
        $decisions = DisputeService::DECISIONS;
        $success = $_SESSION['dispute_success'] ?? null;
        $error = $_SESSION['dispute_error'] ?? null;
        unset($_SESSION['dispute_success'], $_SESSION['dispute_error']);
        include $this->config['base_path'] . '/templates/disputes/show.php';
    }

    public function message(array $params): void
    {
        $this->withDispute($params, function (array $dispute, array $user): void {
            $this->disputes()->addMessage($dispute, (int) $user['id'], (string) ($_POST['body'] ?? ''));
            $_SESSION['dispute_success'] = 'Message added.';
        });
    }

    public function evidence(array $params): void
    {
        $this->withDispute($params, function (array $dispute, array $user): void {
            $file = $_FILES['photo'] ?? null;
            if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new DisputeException('Please choose a photo (JPEG, PNG or WebP, up to ' . $this->config['upload']['max_size_mb'] . ' MB).');
            }
            $this->disputes()->addEvidence($dispute, (int) $user['id'], $file['tmp_name'], (string) ($_POST['note'] ?? ''));
            $_SESSION['dispute_success'] = 'Photo added.';
        });
    }

    /** Evidence photos are private: only the renter, the owner and admins can see them. */
    public function evidenceFile(array $params): void
    {
        $user = Auth::user($this->config);
        $dispute = $this->disputes()->findForViewer((int) ($params['id'] ?? 0), (int) $user['id'], Auth::isAdmin($user));
        $file = $dispute ? $this->disputes()->evidenceFile((int) $dispute['id'], (int) ($params['eid'] ?? 0)) : null;
        if ($file === null) {
            http_response_code(404);
            return;
        }
        $this->sendImage($file['path'], $file['type']);
    }

    private function withDispute(array $params, callable $fn): void
    {
        $user = Auth::user($this->config);
        $id = (int) ($params['id'] ?? 0);
        $dispute = $this->disputes()->findForViewer($id, (int) $user['id'], Auth::isAdmin($user));
        if ($dispute === null) {
            $this->notFound($user);
            return;
        }
        try {
            $fn($dispute, $user);
        } catch (DisputeException $e) {
            $_SESSION['dispute_error'] = $e->getMessage();
        }
        $this->redirect('/disputes/' . $id);
    }

    private function notFound(?array $user): void
    {
        http_response_code(404);
        $currentUser = $user;
        include $this->config['base_path'] . '/templates/404.php';
    }
}

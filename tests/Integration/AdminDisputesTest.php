<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Booking\BookingService;
use Tests\Support\Browser;
use Tests\Support\FakeStripe;
use Tests\Support\IntegrationTestCase;
use Tests\Support\TestEnvironment;

/** Step 7 gate: admin investigates and resolves a dispute end to end, without editing rows, all audit-logged. */
final class AdminDisputesTest extends IntegrationTestCase
{
    private static FakeStripe $stripe;
    private static string $app;
    private static string $photo;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$stripe = FakeStripe::start();
        self::$app = TestEnvironment::server(self::$stripe->appEnv());
        self::$photo = sys_get_temp_dir() . '/rnr-evidence-' . getmypid() . '.jpg';
        $img = imagecreatetruecolor(400, 300);
        imagefilledrectangle($img, 0, 0, 400, 300, imagecolorallocate($img, 150, 60, 40));
        imagejpeg($img, self::$photo);
    }

    private function admin(): array
    {
        [$b, $id] = $this->signedInUser('admin', self::$app);
        $this->db()->exec("UPDATE users SET role = 'admin' WHERE id = {$id}");
        return [$b, $id];
    }

    /**
     * A paid (confirmed) booking: £15.99 × 3 = £47.97, owner share £43.17, owner's Stripe account ready.
     * Returns [renter, owner, requestId, bookingId, ownerId, renterId].
     */
    private function paidBooking(): array
    {
        [$owner, $ownerId] = $this->signedInUser('owner', self::$app);
        [$renter, $renterId] = $this->signedInUser('renter', self::$app);
        $config = require dirname(__DIR__, 2) . '/config/app.php';
        $bookings = new BookingService($this->db(), $config['bookings']);
        $requestId = $bookings->requestRental($renterId, $this->createListing($ownerId, 1599), $this->day(5), $this->day(7), null);
        $bookingId = $bookings->approve($ownerId, $requestId);
        $owner->post('/payouts/onboard');
        $account = (string) $this->db()->query("SELECT stripe_account_id FROM connected_accounts WHERE user_id = {$ownerId}")->fetchColumn();
        $this->webhook('account.updated', ['id' => $account, 'object' => 'account', 'details_submitted' => true, 'charges_enabled' => true, 'payouts_enabled' => true]);
        $r = $renter->post("/rentals/{$requestId}/pay");
        $session = basename((string) $r->location());
        $payment = $this->db()->query("SELECT * FROM payments WHERE checkout_session_id = '{$session}'")->fetch();
        $this->webhook('checkout.session.completed', ['id' => $session, 'object' => 'checkout.session', 'payment_status' => 'paid',
            'amount_total' => (int) $payment['amount_pence'], 'currency' => 'gbp', 'payment_intent' => 'pi_' . substr($session, 8)]);
        $this->assertSame('confirmed', $this->bookingStatus($bookingId));
        return [$renter, $owner, $requestId, $bookingId, $ownerId, $renterId];
    }

    private function webhook(string $type, array $object): array
    {
        [$payload, $sig] = FakeStripe::event($type, $object);
        return FakeStripe::deliver(self::$app, $payload, $sig);
    }

    private function bookingStatus(int $bookingId): string
    {
        return (string) $this->db()->query("SELECT status FROM bookings WHERE id = {$bookingId}")->fetchColumn();
    }

    private function payout(int $bookingId): array
    {
        return $this->db()->query("SELECT amount_pence, status FROM payouts WHERE booking_id = {$bookingId}")->fetch();
    }

    private function audit(string $action): array
    {
        return $this->db()->query("SELECT * FROM audit_log WHERE action = '{$action}' ORDER BY id DESC LIMIT 1")->fetch() ?: [];
    }

    private function flash(Browser $b, string $path): string
    {
        preg_match('/class="form-(?:error|success)">([^<]+)</', $b->get($path)->body, $m);
        return html_entity_decode($m[1] ?? '');
    }

    // ------------------------------------------------------------------------------------------------

    public function testAdminAreaIsInvisibleToEveryoneElse(): void
    {
        [$user, $userId] = $this->signedInUser('normal', self::$app);
        $anon = new Browser(self::$app);
        foreach (['/admin', '/admin/users', "/admin/users/{$userId}", '/admin/bookings', '/admin/disputes', '/admin/audit', '/admin/listings'] as $path) {
            $this->assertSame(404, $user->get($path)->status, $path);
            $this->assertSame(404, $anon->get($path)->status, $path);
        }
        // Even a POST without a CSRF token gets 404, not 419 — nothing reveals the admin area exists.
        $this->assertSame(404, $user->post("/admin/users/{$userId}/suspend", ['reason' => 'trying it on'], false)->status);
        $this->assertSame(404, $user->post("/admin/users/{$userId}/suspend", ['reason' => 'trying it on'])->status);
        $this->assertNull($this->db()->query("SELECT suspended_at FROM users WHERE id = {$userId}")->fetchColumn());
        $this->assertStringNotContainsString('href="/admin"', $user->get('/')->body);

        [$admin] = $this->admin();
        $this->assertSame(200, $admin->get('/admin')->status);
        $this->assertStringContainsString('href="/admin"', $admin->get('/')->body);
    }

    public function testSuspensionSignsTheUserOutAndBlocksLoginAndIsAudited(): void
    {
        [$admin, $adminId] = $this->admin();
        $email = $this->uniqueEmail('member');
        $memberId = $this->createUser($email);
        $member = new Browser(self::$app);
        $member->login($email, 'correct-horse');
        $this->assertSame(200, $member->get('/dashboard')->status);

        $admin->post("/admin/users/{$memberId}/suspend", ['reason' => '']);
        $this->assertStringContainsString('A reason is required', $this->flash($admin, "/admin/users/{$memberId}"));
        $this->assertNull($this->db()->query("SELECT suspended_at FROM users WHERE id = {$memberId}")->fetchColumn());

        $admin->post("/admin/users/{$memberId}/suspend", ['reason' => 'Reported for fraudulent listings']);
        $this->assertRedirectsTo('/login', $member->get('/dashboard'), 'Signed out at once');
        $member->login($email, 'correct-horse');
        $this->assertStringContainsString('This account has been suspended', $this->flash($member, '/login'));

        $entry = $this->audit('user.suspend');
        $this->assertSame([(int) $adminId, 'user', $memberId, 'Reported for fraudulent listings'], [(int) $entry['actor_user_id'], $entry['entity_type'], (int) $entry['entity_id'], $entry['reason']]);
        $this->assertNull(json_decode($entry['before_state'], true)['suspended_at']);
        $this->assertNotNull(json_decode($entry['after_state'], true)['suspended_at']);

        $admin->post("/admin/users/{$memberId}/unsuspend", ['reason' => 'Investigated, no fraud found']);
        $this->assertRedirectsTo('/', $member->login($email, 'correct-horse'));
        $this->assertNotEmpty($this->audit('user.unsuspend'));
    }

    public function testAdminCanWithdrawIdentityAndUnpublishListingsWithAuditTrail(): void
    {
        [$admin] = $this->admin();
        $ownerId = $this->createUser($this->uniqueEmail('owner'));
        $this->db()->exec("UPDATE users SET phone = '+447700911111', phone_verified_at = UTC_TIMESTAMP(), identity_verified_at = UTC_TIMESTAMP() WHERE id = {$ownerId}");
        $this->assertStringContainsString('RentNReturn Verified ✓', (new Browser(self::$app))->get("/people/{$ownerId}")->body);

        $this->assertRedirectsTo("/admin/users/{$ownerId}", $admin->post("/admin/users/{$ownerId}/withdraw-identity", ['reason' => 'ID document reported stolen']));
        $this->assertStringNotContainsString('RentNReturn Verified ✓', (new Browser(self::$app))->get("/people/{$ownerId}")->body);
        $this->assertSame('ID document reported stolen', $this->audit('user.identity_withdraw')['reason']);

        $listingId = $this->createListing($ownerId);
        $admin->post("/admin/listings/{$listingId}/unpublish", ['reason' => 'Prohibited item']);
        $this->assertSame(0, (int) $this->db()->query("SELECT published FROM listings WHERE id = {$listingId}")->fetchColumn());
        $entry = $this->audit('listing.unpublish');
        $this->assertSame([$listingId, '{"published":1}', '{"published":0}'], [(int) $entry['entity_id'], $entry['before_state'], $entry['after_state']]);
    }

    /** The Step 7 pass gate, end to end. */
    public function testDisputeIsInvestigatedAndResolvedWithoutEditingTheDatabase(): void
    {
        [$renter, $owner, $requestId, $bookingId] = $this->paidBooking();
        $owner->post("/rentals/{$requestId}/status", ['to' => 'in_rental']);

        // Renter reports damage, asks for £20.
        $this->assertStringContainsString('Report a problem', $renter->get("/rentals/{$requestId}")->body);
        $r = $renter->post("/rentals/{$requestId}/dispute", ['reason' => 'not_as_described', 'description' => 'The drill battery was dead and would not hold any charge at all.', 'requested_amount' => '20.00']);
        $this->assertMatchesRegularExpression('#^/disputes/\d+$#', (string) parse_url((string) $r->location(), PHP_URL_PATH));
        $disputeId = (int) basename((string) $r->location());
        $this->assertSame('disputed', $this->bookingStatus($bookingId));
        $this->assertSame('held', $this->payout($bookingId)['status']);

        // Evidence and messages from both sides.
        $renter->post("/disputes/{$disputeId}/evidence", ['note' => 'Battery indicator'], true, ['photo' => new \CURLFile(self::$photo, 'image/jpeg', 'battery.jpg')]);
        $renter->post("/disputes/{$disputeId}/messages", ['body' => 'Happy to return it early.']);
        $owner->post("/disputes/{$disputeId}/messages", ['body' => 'It was fully charged when I handed it over.']);
        $page = $owner->get("/disputes/{$disputeId}")->body;
        $this->assertStringContainsString('Happy to return it early.', $page);
        $this->assertStringContainsString('It was fully charged', $page);
        $evidenceId = (int) $this->db()->query("SELECT id FROM dispute_evidence WHERE dispute_id = {$disputeId}")->fetchColumn();
        $photo = $owner->get("/disputes/{$disputeId}/evidence/{$evidenceId}");
        $this->assertSame([200, 'image/jpeg'], [$photo->status, $photo->header('Content-Type')]);
        $this->assertStringNotContainsString('/uploads/', (string) $this->db()->query("SELECT file_path FROM dispute_evidence WHERE id = {$evidenceId}")->fetchColumn(), 'Evidence is not in the public folder');

        // Outsiders see nothing; the parties cannot decide; the booking is paused.
        [$stranger] = $this->signedInUser('stranger', self::$app);
        $this->assertSame(404, $stranger->get("/disputes/{$disputeId}")->status);
        $this->assertSame(404, $stranger->get("/disputes/{$disputeId}/evidence/{$evidenceId}")->status);
        $this->assertSame(404, $renter->post("/admin/disputes/{$disputeId}/resolve", ['decision' => 'refund_full', 'note' => 'I decide for myself'])->status);
        $owner->post("/rentals/{$requestId}/status", ['to' => 'completed']);
        $this->assertSame('disputed', $this->bookingStatus($bookingId));
        $this->assertStringNotContainsString('Record decision', $owner->get("/disputes/{$disputeId}")->body);

        // Admin investigates: dispute page, booking money, then decides a partial refund of £15.99.
        [$admin, $adminId] = $this->admin();
        $this->assertStringContainsString('#' . $disputeId, $admin->get('/admin')->body);
        $this->assertStringContainsString('Record decision', $admin->get("/disputes/{$disputeId}")->body);
        $this->assertStringContainsString('Owner payout', $admin->get("/admin/bookings/{$bookingId}")->body);
        $admin->post("/admin/disputes/{$disputeId}/resolve", ['decision' => 'refund_partial', 'amount' => '15.99', 'note' => 'Battery fault confirmed by photo; one day refunded.']);

        $dispute = $this->db()->query("SELECT status, decision, resolved_amount_pence, resolved_by_user_id FROM disputes WHERE id = {$disputeId}")->fetch();
        $this->assertSame(['status' => 'resolved', 'decision' => 'refund_partial', 'resolved_amount_pence' => 1599, 'resolved_by_user_id' => $adminId], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $dispute));
        $refunds = self::$stripe->requests('/v1/refunds');
        $this->assertSame('1599', end($refunds)['params']['amount']);
        $this->assertSame('in_rental', $this->bookingStatus($bookingId), 'Booking continues where it was');
        // Owner keeps 90% of the remaining £31.98, and the hold is lifted.
        $this->assertSame(['amount_pence' => 2878, 'status' => 'pending'], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $this->payout($bookingId)));
        $this->assertStringContainsString('Battery fault confirmed by photo', $renter->get("/disputes/{$disputeId}")->body);

        $entry = $this->audit('dispute.resolve');
        $this->assertSame([(int) $adminId, $disputeId], [(int) $entry['actor_user_id'], (int) $entry['entity_id']]);
        $this->assertSame('open', json_decode($entry['before_state'], true)['dispute_status']);
        $this->assertSame(['dispute_status' => 'resolved', 'decision' => 'refund_partial', 'refund_pence' => 1599, 'booking_status' => 'in_rental', 'payout' => 'not_completed'], json_decode($entry['after_state'], true));
        $this->assertStringContainsString('dispute.resolve', $admin->get('/admin/audit')->body);

        // Rental finishes normally; the reduced payout goes to the owner.
        $owner->post("/rentals/{$requestId}/status", ['to' => 'completed']);
        $this->assertSame(['amount_pence' => 2878, 'status' => 'transferred'], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $this->payout($bookingId)));
        $transfers = self::$stripe->requests('/v1/transfers');
        $this->assertSame('2878', end($transfers)['params']['amount']);
    }

    public function testFullRefundDecisionCancelsThePayout(): void
    {
        [$renter, $owner, $requestId, $bookingId] = $this->paidBooking();
        $owner->post("/rentals/{$requestId}/status", ['to' => 'in_rental']);
        $renter->post("/rentals/{$requestId}/dispute", ['reason' => 'not_as_described', 'description' => 'This is a completely different item from the listing photos.']);
        $disputeId = (int) $this->db()->query("SELECT id FROM disputes WHERE booking_id = {$bookingId}")->fetchColumn();
        [$admin] = $this->admin();

        $admin->post("/admin/disputes/{$disputeId}/resolve", ['decision' => 'refund_full', 'note' => 'short']);
        $this->assertStringContainsString('Explain the decision', $this->flash($admin, "/disputes/{$disputeId}"));
        $admin->post("/admin/disputes/{$disputeId}/resolve", ['decision' => 'refund_full', 'note' => 'Item was not as described; full refund.']);
        $this->assertSame('refunded', $this->bookingStatus($bookingId));
        $this->assertSame(['amount_pence' => 0, 'status' => 'cancelled'], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $this->payout($bookingId)));
        $this->assertSame('refunded', $this->db()->query("SELECT status FROM payments WHERE booking_id = {$bookingId}")->fetchColumn());
        // Cannot be decided twice.
        $admin->post("/admin/disputes/{$disputeId}/resolve", ['decision' => 'no_refund', 'note' => 'Changing my mind here.']);
        $this->assertSame('refund_full', $this->db()->query("SELECT decision FROM disputes WHERE id = {$disputeId}")->fetchColumn());
    }

    public function testDisputeRulesAreEnforced(): void
    {
        [$renter, $owner, $requestId, $bookingId] = $this->paidBooking();
        $renter->post("/rentals/{$requestId}/dispute", ['reason' => 'damage', 'description' => 'too short']);
        $this->assertStringContainsString('at least 20 characters', $this->flash($renter, "/rentals/{$requestId}/dispute"));
        $renter->post("/rentals/{$requestId}/dispute", ['reason' => 'damage', 'description' => 'A long enough description of the problem.', 'requested_amount' => '999.00']);
        $this->assertStringContainsString('at most £47.97', $this->flash($renter, "/rentals/{$requestId}/dispute"));
        $renter->post("/rentals/{$requestId}/dispute", ['reason' => 'damage', 'description' => 'A long enough description of the problem.']);
        $owner->post("/rentals/{$requestId}/dispute", ['reason' => 'damage', 'description' => 'A second dispute about the same booking.']);
        $this->assertSame(1, (int) $this->db()->query("SELECT COUNT(*) FROM disputes WHERE booking_id = {$bookingId}")->fetchColumn());

        // Window: a completed rental that ended more than 14 days ago can no longer be disputed.
        [$r2, $o2, $req2, $b2] = $this->paidBooking();
        $o2->post("/rentals/{$req2}/status", ['to' => 'in_rental']);
        $o2->post("/rentals/{$req2}/status", ['to' => 'completed']);
        $this->db()->exec("UPDATE bookings SET end_date = '{$this->day(-15)}', start_date = '{$this->day(-17)}' WHERE id = {$b2}");
        $this->db()->exec("UPDATE rental_requests SET end_date = '{$this->day(-15)}', start_date = '{$this->day(-17)}' WHERE id = {$req2}");
        $r2->post("/rentals/{$req2}/dispute", ['reason' => 'damage', 'description' => 'Too late to report this problem now.']);
        $this->assertStringContainsString('within 14 days', $this->flash($r2, "/rentals/{$req2}/dispute"));

        // An unpaid booking cannot be disputed at all.
        [$ownerB, $ownerBId] = $this->signedInUser('owner', self::$app);
        [$renterB, $renterBId] = $this->signedInUser('renter', self::$app);
        $config = require dirname(__DIR__, 2) . '/config/app.php';
        $bs = new BookingService($this->db(), $config['bookings']);
        $req3 = $bs->requestRental($renterBId, $this->createListing($ownerBId), $this->day(3), $this->day(4), null);
        $bs->approve($ownerBId, $req3);
        $this->assertSame(404, $renterB->get("/rentals/{$req3}/dispute")->status);
    }

    public function testChargebacksAreRecordedSeparatelyAndHoldThePayout(): void
    {
        [, , , $bookingId] = $this->paidBooking();
        $chargeId = (string) $this->db()->query("SELECT charge_id FROM payments WHERE booking_id = {$bookingId}")->fetchColumn();
        $dp = ['id' => 'dp_test_' . bin2hex(random_bytes(4)), 'object' => 'dispute', 'charge' => $chargeId, 'amount' => 4797, 'reason' => 'fraudulent', 'status' => 'needs_response'];

        $this->assertSame([200, 'chargeback_recorded'], $this->webhook('charge.dispute.created', $dp));
        $this->assertSame([200, 'already_recorded'], $this->webhook('charge.dispute.created', $dp), 'Re-sent event is harmless');
        $row = $this->db()->query("SELECT source, status, opened_by_role, provider_dispute_id FROM disputes WHERE booking_id = {$bookingId}")->fetch();
        $this->assertSame(['source' => 'chargeback', 'status' => 'open', 'opened_by_role' => 'bank', 'provider_dispute_id' => $dp['id']], $row);
        $this->assertSame('held', $this->payout($bookingId)['status']);
        $this->assertSame('confirmed', $this->bookingStatus($bookingId), 'A chargeback does not change the rental itself');

        $this->assertSame([200, 'chargeback_lost'], $this->webhook('charge.dispute.closed', ['status' => 'lost'] + $dp));
        $this->assertSame('held', $this->payout($bookingId)['status'], 'Payout stays held for an admin to decide');
        $this->assertSame(-4797, (int) $this->db()->query("SELECT amount_pence FROM payment_ledger WHERE booking_id = {$bookingId} AND entry_type = 'chargeback'")->fetchColumn());

        [, , , $b2] = $this->paidBooking();
        $c2 = (string) $this->db()->query("SELECT charge_id FROM payments WHERE booking_id = {$b2}")->fetchColumn();
        $dp2 = ['id' => 'dp_test_' . bin2hex(random_bytes(4)), 'object' => 'dispute', 'charge' => $c2, 'amount' => 4797, 'reason' => 'product_not_received', 'status' => 'needs_response'];
        $this->webhook('charge.dispute.created', $dp2);
        $this->assertSame([200, 'chargeback_won'], $this->webhook('charge.dispute.closed', ['status' => 'won'] + $dp2));
        $this->assertSame('pending', $this->payout($b2)['status'], 'Won: hold lifted');
    }

    public function testAdminRefundAndPayoutRetryNeedAReasonAndAreAudited(): void
    {
        [, $owner, $requestId, $bookingId] = $this->paidBooking();
        [$admin] = $this->admin();
        $admin->post("/admin/bookings/{$bookingId}/refund", ['amount' => '5.00', 'reason' => '']);
        $this->assertStringContainsString('Enter an amount', $this->flash($admin, "/admin/bookings/{$bookingId}"));
        $admin->post("/admin/bookings/{$bookingId}/refund", ['amount' => '5.00', 'reason' => 'Goodwill: late handover']);
        $this->assertSame(500, (int) $this->db()->query("SELECT refunded_pence FROM payments WHERE booking_id = {$bookingId}")->fetchColumn());
        $entry = $this->audit('booking.refund');
        $this->assertSame('Goodwill: late handover', $entry['reason']);
        $this->assertSame(0, json_decode($entry['before_state'], true)['refunded_pence']);
        $this->assertSame(500, json_decode($entry['after_state'], true)['refunded_pence']);

        self::$stripe->config(['fail_next_transfer' => '1']);
        $owner->post("/rentals/{$requestId}/status", ['to' => 'in_rental']);
        $owner->post("/rentals/{$requestId}/status", ['to' => 'completed']);
        $this->assertSame('failed', $this->payout($bookingId)['status']);
        $admin->post("/admin/bookings/{$bookingId}/retry-payout", ['reason' => 'Stripe balance topped up']);
        $this->assertSame('transferred', $this->payout($bookingId)['status']);
        $this->assertSame('{"result":"transferred"}', $this->audit('booking.payout_retry')['after_state']);
        // There is no way to set a payment or booking status directly.
        $this->assertSame(404, $admin->post("/admin/bookings/{$bookingId}/status", ['status' => 'completed', 'reason' => 'force it'])->status);
    }

    public function testAdminRoleOnlyFromTheCommandLine(): void
    {
        $email = $this->uniqueEmail('staff');
        $id = $this->createUser($email, 'correct-horse', false);
        $env = 'DB_USERNAME=' . escapeshellarg(TestEnvironment::dbConfig()['username']) . ' DB_PASSWORD=' . escapeshellarg(TestEnvironment::dbConfig()['password'])
            . ' DB_DATABASE=' . TestEnvironment::DB_NAME . ' LOG_PATH=' . escapeshellarg(TestEnvironment::logDir());
        $cli = $env . ' ' . PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/admin.php');
        $out = (string) shell_exec($cli . ' grant ' . escapeshellarg($email) . ' "New support lead" 2>&1');
        $this->assertStringContainsString('has not verified their email', $out);
        $this->db()->exec("UPDATE users SET email_verified_at = UTC_TIMESTAMP() WHERE id = {$id}");
        $this->assertStringContainsString('Granted admin role', (string) shell_exec($cli . ' grant ' . escapeshellarg($email) . ' "New support lead" 2>&1'));
        $this->assertSame('admin', $this->db()->query("SELECT role FROM users WHERE id = {$id}")->fetchColumn());
        $this->assertSame('New support lead', $this->audit('user.role_grant')['reason']);
        shell_exec($cli . ' revoke ' . escapeshellarg($email) . ' "Left the company" 2>&1');
        $this->assertSame('user', $this->db()->query("SELECT role FROM users WHERE id = {$id}")->fetchColumn());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Booking\BookingService;
use App\Notifications\Notifier;
use Tests\Support\Browser;
use Tests\Support\FakeStripe;
use Tests\Support\IntegrationTestCase;
use Tests\Support\TestEnvironment;

/** Step 8 gate: renter and owner get the right message at each step; privacy and account controls. */
final class NotificationsAndAccountTest extends IntegrationTestCase
{
    private static FakeStripe $stripe;
    private static string $app;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$stripe = FakeStripe::start();
        self::$app = TestEnvironment::server(self::$stripe->appEnv());
    }

    /** @return string[] subjects of emails sent to $email, in order */
    private function subjects(string $email): array
    {
        return array_column(TestEnvironment::emailsTo($email), 'subject');
    }

    private function user(string $prefix): array
    {
        $email = $this->uniqueEmail($prefix);
        $id = $this->createUser($email, 'correct-horse', true, ucfirst($prefix) . ' Person');
        $b = new Browser(self::$app);
        $b->login($email, 'correct-horse');
        return [$b, $id, $email];
    }

    private function webhook(string $type, array $object): void
    {
        [$payload, $sig] = FakeStripe::event($type, $object);
        FakeStripe::deliver(self::$app, $payload, $sig);
    }

    /** The checklist's demo: the full renter/owner journey and the notifications each side receives. */
    public function testEachSideIsToldAtEveryStepOfTheJourney(): void
    {
        [$owner, $ownerId, $ownerEmail] = $this->user('owner');
        [$renter, $renterId, $renterEmail] = $this->user('renter');
        $listingId = $this->createListing($ownerId, 1599, null, null, 'Hedge Trimmer');

        $r = $renter->post("/listings/{$listingId}/request", ['start_date' => $this->day(5), 'end_date' => $this->day(7)]);
        $requestId = (int) basename((string) $r->location());
        $this->assertSame(['New rental request: Hedge Trimmer'], $this->subjects($ownerEmail));

        $owner->post("/requests/{$requestId}/accept");
        $approved = TestEnvironment::emailsTo($renterEmail)[0];
        $this->assertSame('Approved — please pay for Hedge Trimmer', $approved['subject']);
        $due = (string) $this->db()->query("SELECT payment_due_at FROM bookings WHERE rental_request_id = {$requestId}")->fetchColumn();
        $this->assertStringContainsString((new \DateTimeImmutable($due, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/London'))->format('j M Y, H:i'), $approved['body'], 'The same deadline as on the booking page');
        $this->assertStringContainsString('/rentals/' . $requestId, $approved['body']);

        // Owner sets up payouts; renter pays; Stripe confirms.
        $owner->post('/payouts/onboard');
        $account = (string) $this->db()->query("SELECT stripe_account_id FROM connected_accounts WHERE user_id = {$ownerId}")->fetchColumn();
        $this->webhook('account.updated', ['id' => $account, 'object' => 'account', 'details_submitted' => true, 'charges_enabled' => true, 'payouts_enabled' => true]);
        $session = basename((string) $renter->post("/rentals/{$requestId}/pay")->location());
        $this->webhook('checkout.session.completed', ['id' => $session, 'object' => 'checkout.session', 'payment_status' => 'paid', 'amount_total' => 4797, 'currency' => 'gbp', 'payment_intent' => 'pi_' . substr($session, 8)]);

        $owner->post("/rentals/{$requestId}/status", ['to' => 'handover_ready']);
        $renter->post("/rentals/{$requestId}/status", ['to' => 'in_rental']);
        $renter->post("/rentals/{$requestId}/status", ['to' => 'return_pending']);
        $owner->post("/rentals/{$requestId}/status", ['to' => 'completed']);

        $this->assertSame([
            'Approved — please pay for Hedge Trimmer',
            'Booking confirmed: Hedge Trimmer',
            'Ready for collection: Hedge Trimmer',
            'Rental complete: Hedge Trimmer',
        ], $this->subjects($renterEmail));
        $this->assertSame([
            'New rental request: Hedge Trimmer',
            'Booking paid: Hedge Trimmer',
            'Handed over: Hedge Trimmer',
            'Item returned: Hedge Trimmer',
            "You've been paid £43.17: Hedge Trimmer",
        ], $this->subjects($ownerEmail));
        $this->assertSame(0, (int) $this->db()->query("SELECT COUNT(*) FROM notifications WHERE status <> 'sent'")->fetchColumn(), 'Everything delivered');
    }

    public function testDeclineCancelAndRefundNotifications(): void
    {
        [$owner, $ownerId, $ownerEmail] = $this->user('owner');
        [$renter, , $renterEmail] = $this->user('renter');
        $listingId = $this->createListing($ownerId, 1000, null, null, 'Ladder');
        $a = (int) basename((string) $renter->post("/listings/{$listingId}/request", ['start_date' => $this->day(3), 'end_date' => $this->day(4)])->location());
        $owner->post("/requests/{$a}/decline");
        $b = (int) basename((string) $renter->post("/listings/{$listingId}/request", ['start_date' => $this->day(8), 'end_date' => $this->day(9)])->location());
        $renter->post("/rentals/{$b}/cancel-request");
        $this->assertContains('Request declined: Ladder', $this->subjects($renterEmail));
        $this->assertContains('Request withdrawn: Ladder', $this->subjects($ownerEmail));
    }

    /** A change that is rolled back sends nothing (the outbox row is in the same transaction). */
    public function testNoMessageForAChangeThatDidNotHappen(): void
    {
        [$owner, $ownerId] = $this->user('owner');
        [$alice, , $aliceEmail] = $this->user('alice');
        [$bob, , $bobEmail] = $this->user('bob');
        $listingId = $this->createListing($ownerId);
        $a = (int) basename((string) $alice->post("/listings/{$listingId}/request", ['start_date' => $this->day(10), 'end_date' => $this->day(12)])->location());
        $b = (int) basename((string) $bob->post("/listings/{$listingId}/request", ['start_date' => $this->day(11), 'end_date' => $this->day(13)])->location());
        $owner->post("/requests/{$a}/accept");
        $owner->post("/requests/{$b}/accept"); // refused: dates taken
        $this->assertContains('Approved — please pay for Test Drill', $this->subjects($aliceEmail));
        $this->assertSame([], $this->subjects($bobEmail));
    }

    public function testTextsOnlyWhenOptedInWithAVerifiedMobile(): void
    {
        [$owner, $ownerId] = $this->user('owner');
        [$renter, $renterId] = $this->user('renter');
        $renter->post('/profile/notifications', ['notify_sms' => '1']);
        $this->assertSame(0, (int) $this->db()->query("SELECT notify_sms FROM users WHERE id = {$renterId}")->fetchColumn(), 'No texts without a verified mobile');

        $this->db()->exec("UPDATE users SET phone = '+447700922222', phone_verified_at = UTC_TIMESTAMP() WHERE id = {$renterId}");
        $renter->post('/profile/notifications', ['notify_sms' => '1', 'marketing' => '1']);
        $prefs = $this->db()->query("SELECT notify_sms, marketing_opt_in_at FROM users WHERE id = {$renterId}")->fetch();
        $this->assertSame(1, (int) $prefs['notify_sms']);
        $this->assertNotNull($prefs['marketing_opt_in_at']);

        $listingId = $this->createListing($ownerId, 1000, null, null, 'Saw');
        $id = (int) basename((string) $renter->post("/listings/{$listingId}/request", ['start_date' => $this->day(3), 'end_date' => $this->day(3)])->location());
        $owner->post("/requests/{$id}/accept");
        $texts = TestEnvironment::texts('+447700922222');
        $this->assertCount(1, $texts);
        $this->assertStringStartsWith('RentNReturn: Approved — please pay for Saw.', $texts[0]['body']);

        $renter->post('/profile/notifications', []);
        $this->assertSame(['notify_sms' => 0, 'marketing_opt_in_at' => null], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $this->db()->query("SELECT notify_sms, marketing_opt_in_at FROM users WHERE id = {$renterId}")->fetch()));
    }

    public function testExpiryFromTheHourlyJobNotifiesBothSides(): void
    {
        [$owner, $ownerId, $ownerEmail] = $this->user('owner');
        [$renter, , $renterEmail] = $this->user('renter');
        $listingId = $this->createListing($ownerId, 1000, null, null, 'Mixer');
        $id = (int) basename((string) $renter->post("/listings/{$listingId}/request", ['start_date' => $this->day(6), 'end_date' => $this->day(7)])->location());
        $owner->post("/requests/{$id}/accept");
        $this->db()->exec("UPDATE bookings SET payment_due_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE rental_request_id = {$id}");

        $config = require dirname(__DIR__, 2) . '/config/app.php';
        $config['base_path'] = dirname(__DIR__, 2);
        $config['mail']['log_path'] = TestEnvironment::mailLogPath();
        $notifier = new Notifier($this->db(), $config);
        (new BookingService($this->db(), $config['bookings'], $notifier))->expireOverdue();
        $notifier->deliverPending(new \App\Mail\Mailer($config), new \App\Sms\SmsSender($config['sms']));
        $this->assertContains('Booking released: Mixer', $this->subjects($renterEmail));
        $this->assertContains('Booking released: Mixer', $this->subjects($ownerEmail));
    }

    // ---------------------------------------------------------------- account controls

    public function testEmailChangeIsReverifiedAndTheOldAddressIsTold(): void
    {
        [$b, $id, $old] = $this->user('mover');
        $other = new Browser(self::$app);
        $other->login($old, 'correct-horse');
        $new = $this->uniqueEmail('moved');

        $b->post('/profile/email', ['new_email' => $new, 'password' => 'wrong-password']);
        $this->assertSame([], TestEnvironment::emailsTo($new));
        $b->post('/profile/email', ['new_email' => $new, 'password' => 'correct-horse']);
        $this->assertSame($old, $this->db()->query("SELECT email FROM users WHERE id = {$id}")->fetchColumn(), 'Unchanged until confirmed');
        $this->assertStringContainsString('Waiting for you to confirm ' . $new, $b->get('/profile')->body);

        $link = $this->linkFromEmail($new, '/profile/email/confirm');
        $this->assertRedirectsTo('/login', $b->get($link));
        $row = $this->db()->query("SELECT email, pending_email, email_verified_at FROM users WHERE id = {$id}")->fetch();
        $this->assertSame([$new, null], [$row['email'], $row['pending_email']]);
        $this->assertNotNull($row['email_verified_at']);
        $toOld = TestEnvironment::emailsTo($old);
        $this->assertSame('Your RentNReturn email address was changed', end($toOld)['subject']);
        $this->assertRedirectsTo('/login', $other->get('/dashboard'), 'Other sessions signed out');
        $this->assertRedirectsTo('/', (new Browser(self::$app))->login($new, 'correct-horse'));
        $this->assertRedirectsTo('/login', (new Browser(self::$app))->get($link), 'Link is single use');

        // Asking for an address that is already taken looks the same but sends nothing and changes nothing.
        [$c, $cId] = $this->user('copier');
        $c->post('/profile/email', ['new_email' => $new, 'password' => 'correct-horse']);
        $this->assertNull($this->db()->query("SELECT pending_email FROM users WHERE id = {$cId}")->fetchColumn());
        $confirmations = array_filter(TestEnvironment::emailsTo($new), static fn ($m) => str_contains($m['subject'], 'Confirm your new email'));
        $this->assertCount(1, $confirmations, 'Only the original confirmation; nothing sent for the taken address');
    }

    public function testDataExportContainsOnlyTheUsersOwnData(): void
    {
        [$b, $id, $email] = $this->user('exporter');
        $mine = $this->createListing($id, 1234, null, null, 'My Own Drill');
        $this->createListing($this->createUser($this->uniqueEmail('someone')), 999, null, null, 'Someone Else Item');
        $r = $b->get('/profile/export');
        $this->assertSame('application/json; charset=utf-8', $r->header('Content-Type'));
        $this->assertStringContainsString('attachment; filename="rentnreturn-my-data-', (string) $r->header('Content-Disposition'));
        $data = json_decode($r->body, true);
        $this->assertSame($email, $data['account']['email']);
        $this->assertSame(['My Own Drill'], array_column($data['listings'], 'title'));
        $this->assertStringNotContainsString('Someone Else Item', $r->body);
        $this->assertArrayNotHasKey('password_hash', $data['account']);
        $this->assertSame((int) $mine, (int) $data['listings'][0]['id']);
    }

    public function testAccountClosureRemovesPersonalDataButKeepsRecords(): void
    {
        [$owner, $ownerId, $ownerEmail] = $this->user('closer');
        [$renter, , $renterEmail] = $this->user('renter');
        $listingId = $this->createListing($ownerId, 1000, null, null, 'Tile Cutter');
        $this->db()->exec("UPDATE users SET phone = '+447700933333', phone_verified_at = UTC_TIMESTAMP(), display_name = 'Tilly' WHERE id = {$ownerId}");
        $photo = 'uploads/listings/' . $listingId . '_0_test.jpg';
        @mkdir(dirname(__DIR__, 2) . '/public/uploads/listings', 0755, true);
        file_put_contents(dirname(__DIR__, 2) . '/public/' . $photo, 'x');
        $this->db()->exec("INSERT INTO listing_images (listing_id, file_path, sort_order) VALUES ({$listingId}, '{$photo}', 0)");

        // An approved booking blocks closure.
        $id = (int) basename((string) $renter->post("/listings/{$listingId}/request", ['start_date' => $this->day(3), 'end_date' => $this->day(4)])->location());
        $owner->post("/requests/{$id}/accept");
        $owner->post('/profile/close', ['confirm' => 'CLOSE', 'password' => 'correct-horse']);
        $this->assertNull($this->db()->query("SELECT closed_at FROM users WHERE id = {$ownerId}")->fetchColumn());
        $this->assertStringContainsString('still have bookings, payouts or disputes in progress', $owner->get('/profile')->body);

        // Once that is over (renter cancels), with another open request pending, closure goes ahead.
        $renter->post("/rentals/{$id}/status", ['to' => 'cancelled']);
        $pending = (int) basename((string) $renter->post("/listings/{$listingId}/request", ['start_date' => $this->day(9), 'end_date' => $this->day(9)])->location());
        $owner->post('/profile/close', ['confirm' => 'nope', 'password' => 'correct-horse']);
        $this->assertNull($this->db()->query("SELECT closed_at FROM users WHERE id = {$ownerId}")->fetchColumn());
        $this->assertRedirectsTo('/login', $owner->post('/profile/close', ['confirm' => 'CLOSE', 'password' => 'correct-horse']));

        $u = $this->db()->query("SELECT email, name, display_name, phone, email_verified_at, phone_verified_at, closed_at FROM users WHERE id = {$ownerId}")->fetch();
        $this->assertSame(['email' => "closed-{$ownerId}@closed.invalid", 'name' => 'Closed account', 'display_name' => null, 'phone' => null, 'email_verified_at' => null, 'phone_verified_at' => null],
            array_diff_key($u, ['closed_at' => 1]));
        $this->assertNotNull($u['closed_at']);
        $this->assertFileDoesNotExist(dirname(__DIR__, 2) . '/public/' . $photo);
        $this->assertSame(0, (int) $this->db()->query("SELECT COUNT(*) FROM listing_images WHERE listing_id = {$listingId}")->fetchColumn());
        $this->assertSame(0, (int) $this->db()->query("SELECT published FROM listings WHERE id = {$listingId}")->fetchColumn());
        $this->assertSame('declined', $this->db()->query("SELECT status FROM rental_requests WHERE id = {$pending}")->fetchColumn());
        $this->assertContains('Request declined: Tile Cutter', $this->subjects($renterEmail), 'The renter is told');
        $this->assertSame(1, (int) $this->db()->query("SELECT COUNT(*) FROM bookings WHERE rental_request_id = {$id}")->fetchColumn(), 'Booking record kept');
        $this->assertSame('user.close', $this->db()->query("SELECT action FROM audit_log WHERE entity_type = 'user' AND entity_id = {$ownerId} ORDER BY id DESC LIMIT 1")->fetchColumn());

        $this->assertRedirectsTo('/login', (new Browser(self::$app))->login($ownerEmail, 'correct-horse'), 'Cannot log in any more');
        $this->assertStringNotContainsString('Tilly', (new Browser(self::$app))->get("/people/{$ownerId}")->body);
    }
}

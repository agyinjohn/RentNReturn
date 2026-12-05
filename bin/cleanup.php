<?php

declare(strict_types=1);

/*
 * Housekeeping — run hourly from cron / Task Scheduler:
 *   php bin/cleanup.php
 * Removes expired rate-limit counters and old tokens, abandoned listing draft photos (older than 24h)
 * and leftover temporary AI upload files (older than 1h). Releases approved bookings whose payment
 * deadline passed, expires requests the owner never answered before their start date, and (with Stripe
 * configured) retries owner payouts that failed or were waiting for the owner's payout account, and sends
 * queued notifications.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$config = require dirname(__DIR__) . '/bootstrap.php';
$pdo = App\Database::get($config);

$removeOlderThan = static function (string $dir, int $seconds): int {
    $removed = 0;
    foreach (glob(rtrim($dir, '/') . '/*') ?: [] as $file) {
        if (is_file($file) && basename($file) !== '.htaccess' && filemtime($file) < time() - $seconds && @unlink($file)) {
            $removed++;
        }
    }
    return $removed;
};

$counts = [
    'rate_limits' => (new App\RateLimiter($pdo))->purgeExpired(),
    'user_tokens' => (new App\UserTokens($pdo))->purgeOld(),
    'draft_images' => $removeOlderThan($config['upload']['draft_images_path'], 86400),
    'tmp_files' => $removeOlderThan($config['upload']['tmp_path'], 3600),
];
$notifier = new App\Notifications\Notifier($pdo, $config);
$expired = (new App\Booking\BookingService($pdo, $config['bookings'], $notifier))->expireOverdue();
$counts['expired_bookings'] = $expired['bookings'];
$counts['expired_requests'] = $expired['requests'];
if ($config['stripe']['secret_key'] !== '') {
    // Pay owners for completed rentals whose transfer failed or was waiting for their payout account.
    $released = (new App\Payments\PaymentService($pdo, new App\Payments\StripeGateway($config['stripe']), new App\Booking\BookingService($pdo, $config['bookings'], $notifier), $config, $notifier))->releaseDuePayouts();
    $counts['payouts_transferred'] = count(array_filter($released, static fn (string $r): bool => $r === 'transferred'));
}

// Send any notifications still waiting (e.g. queued by the hourly expiry above, or retries).
$counts['notifications_requeued'] = $notifier->retryFailed();
$counts['notifications_sent'] = $notifier->deliverPending(new App\Mail\Mailer($config), new App\Sms\SmsSender($config['sms']), 500);

App\Logger::info('Cleanup completed', $counts);
foreach ($counts as $what => $n) {
    echo "{$what}: {$n}", PHP_EOL;
}

<?php
use App\Booking\Money;

ob_start();
$currentUser = $user;
$adminSection = '';
?>
<div class="wrap admin-page">
  <h1 class="page-title">Admin overview</h1>
  <?php include __DIR__ . '/_header.php'; ?>
  <div class="admin-stats">
    <?php foreach ($stats as $label => $n): ?>
      <div class="admin-stat <?= $n > 0 && $label !== 'Bookings awaiting payment' ? 'attention' : '' ?>"><span><?= (int) $n ?></span><?= htmlspecialchars($label) ?></div>
    <?php endforeach; ?>
  </div>

  <h2>Open disputes</h2>
  <?php if (!$openDisputes): ?><p class="meta">None.</p><?php else: ?>
    <table class="admin-table"><thead><tr><th>#</th><th>Item</th><th>Type</th><th>Reason</th><th>Opened</th></tr></thead><tbody>
    <?php foreach ($openDisputes as $d): ?>
      <tr><td><a href="/disputes/<?= (int) $d['id'] ?>">#<?= (int) $d['id'] ?></a></td><td><?= htmlspecialchars($d['title']) ?></td>
        <td><?= $d['source'] === 'chargeback' ? 'Card chargeback' : 'Renter/owner' ?></td><td><?= htmlspecialchars($d['reason']) ?></td><td><?= htmlspecialchars($d['created_at']) ?></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endif; ?>

  <h2>Failed refunds</h2>
  <?php if (!$failedRefunds): ?><p class="meta">None.</p><?php else: ?>
    <table class="admin-table"><thead><tr><th>Booking</th><th>Amount</th><th>Reason</th><th>Error</th></tr></thead><tbody>
    <?php foreach ($failedRefunds as $r): ?>
      <tr><td><a href="/admin/bookings/<?= (int) $r['booking_id'] ?>">#<?= (int) $r['booking_id'] ?></a></td><td><?= Money::format((int) $r['amount_pence']) ?></td>
        <td><?= htmlspecialchars($r['reason']) ?></td><td><?= htmlspecialchars((string) $r['failure_reason']) ?></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endif; ?>

  <h2>Payouts held or failed</h2>
  <?php if (!$problemPayouts): ?><p class="meta">None.</p><?php else: ?>
    <table class="admin-table"><thead><tr><th>Booking</th><th>Amount</th><th>Status</th><th>Note</th></tr></thead><tbody>
    <?php foreach ($problemPayouts as $p): ?>
      <tr><td><a href="/admin/bookings/<?= (int) $p['booking_id'] ?>">#<?= (int) $p['booking_id'] ?></a></td><td><?= Money::format((int) $p['amount_pence']) ?></td>
        <td><?= htmlspecialchars($p['status']) ?></td><td><?= htmlspecialchars((string) $p['note']) ?></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endif; ?>

  <h2>Failed Stripe webhooks</h2>
  <?php if (!$failedWebhooks): ?><p class="meta">None. (Stripe retries failed deliveries for 3 days.)</p><?php else: ?>
    <table class="admin-table"><thead><tr><th>Received</th><th>Event</th><th>Attempts</th><th>Error</th></tr></thead><tbody>
    <?php foreach ($failedWebhooks as $w): ?>
      <tr><td><?= htmlspecialchars($w['received_at']) ?></td><td><?= htmlspecialchars($w['event_type']) ?><br><span class="meta"><?= htmlspecialchars($w['event_id']) ?></span></td>
        <td><?= (int) $w['attempts'] ?></td><td><?= htmlspecialchars((string) $w['error']) ?></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endif; ?>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Admin';
include dirname(__DIR__) . '/layout.php';

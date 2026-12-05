<?php
use App\Booking\BookingStatus;
use App\Booking\Money;

ob_start();
$currentUser = $user;
$adminSection = 'bookings';
?>
<div class="wrap admin-page">
  <h1 class="page-title">Booking #<?= (int) $booking['id'] ?>: <?= htmlspecialchars($booking['title']) ?></h1>
  <?php include __DIR__ . '/_header.php'; ?>
  <dl class="rental-facts">
    <dt>Status</dt><dd><span class="status-badge status-<?= BookingStatus::tone($booking['status']) ?>"><?= htmlspecialchars(BookingStatus::label($booking['status'])) ?></span></dd>
    <dt>Dates</dt><dd><?= htmlspecialchars($booking['start_date'] . ' → ' . $booking['end_date']) ?> (<?= (int) $booking['days'] ?> days)</dd>
    <dt>Price</dt><dd><?= Money::format((int) $booking['price_daily_pence']) ?>/day = <?= Money::format((int) $booking['total_pence']) ?></dd>
    <dt>Renter</dt><dd><a href="/admin/users/<?= (int) $booking['renter_id'] ?>"><?= htmlspecialchars($booking['renter_name'] . ' — ' . $booking['renter_email']) ?></a></dd>
    <dt>Owner</dt><dd><a href="/admin/users/<?= (int) $booking['owner_id'] ?>"><?= htmlspecialchars($booking['owner_name'] . ' — ' . $booking['owner_email']) ?></a></dd>
    <dt>Payment due by</dt><dd><?= htmlspecialchars((string) ($booking['payment_due_at'] ?? '—')) ?> UTC</dd>
  </dl>

  <h2>Payments</h2>
  <table class="admin-table"><thead><tr><th>#</th><th>Status</th><th>Charged</th><th>Fee</th><th>Owner share</th><th>Refunded</th><th>Method</th><th>Stripe</th></tr></thead><tbody>
  <?php foreach ($payments as $p): ?>
    <tr><td><?= (int) $p['id'] ?></td><td><?= htmlspecialchars($p['status']) ?></td><td><?= Money::format((int) $p['amount_pence']) ?></td><td><?= Money::format((int) $p['platform_fee_pence']) ?></td>
      <td><?= Money::format((int) $p['owner_amount_pence']) ?></td><td><?= Money::format((int) $p['refunded_pence']) ?></td>
      <td><?= htmlspecialchars(\App\Payments\PaymentService::describeMethod($p)) ?></td><td class="meta"><?= htmlspecialchars((string) ($p['payment_intent_id'] ?? $p['checkout_session_id'])) ?></td></tr>
  <?php endforeach; ?></tbody></table>

  <?php if ($paid && $refundable > 0): ?>
    <h3>Refund the renter</h3>
    <p class="meta">Up to <?= Money::format($refundable) ?>. The owner's payout is reduced in proportion (or cancelled for a full refund).</p>
    <?php $action = '/admin/bookings/' . (int) $booking['id'] . '/refund'; $label = 'Refund'; $danger = true;
          $extraFields = '<input type="text" name="amount" required inputmode="decimal" placeholder="Amount, e.g. ' . Money::toPoundsString($refundable) . '">';
          include __DIR__ . '/_reason_form.php'; $extraFields = ''; ?>
  <?php endif; ?>

  <h2>Refunds</h2>
  <?php if (!$refunds): ?><p class="meta">None.</p><?php else: ?>
  <table class="admin-table"><thead><tr><th>When</th><th>Amount</th><th>Status</th><th>By</th><th>Reason</th></tr></thead><tbody>
  <?php foreach ($refunds as $r): ?>
    <tr><td><?= htmlspecialchars($r['created_at']) ?></td><td><?= Money::format((int) $r['amount_pence']) ?></td><td><?= htmlspecialchars($r['status']) ?><?= $r['failure_reason'] ? ' — ' . htmlspecialchars($r['failure_reason']) : '' ?></td>
      <td><?= htmlspecialchars($r['actor']) ?></td><td><?= htmlspecialchars($r['reason']) ?></td></tr>
  <?php endforeach; ?></tbody></table>
  <?php endif; ?>

  <h2>Owner payout</h2>
  <?php if (!$payout): ?><p class="meta">None yet (created when the payment is confirmed).</p><?php else: ?>
    <p><?= Money::format((int) $payout['amount_pence']) ?> — <strong><?= htmlspecialchars($payout['status']) ?></strong> <?= $payout['note'] ? '(' . htmlspecialchars($payout['note']) . ')' : '' ?>
      <?= $payout['stripe_transfer_id'] ? '<span class="meta">' . htmlspecialchars($payout['stripe_transfer_id']) . '</span>' : '' ?></p>
    <?php if (in_array($payout['status'], ['failed', 'awaiting_owner_account', 'pending'], true)): ?>
      <?php $action = '/admin/bookings/' . (int) $booking['id'] . '/retry-payout'; $label = 'Retry payout now'; $danger = false; include __DIR__ . '/_reason_form.php'; ?>
      <p class="meta">A payout is only sent once the rental is completed and the owner's Stripe account can receive it.</p>
    <?php endif; ?>
  <?php endif; ?>

  <h2>Money ledger</h2>
  <table class="admin-table"><thead><tr><th>When</th><th>Entry</th><th>Amount</th><th>Reference</th><th>By</th><th>Reason</th></tr></thead><tbody>
  <?php foreach ($ledger as $l): ?>
    <tr><td><?= htmlspecialchars($l['created_at']) ?></td><td><?= htmlspecialchars($l['entry_type']) ?></td>
      <td><?= ((int) $l['amount_pence'] < 0 ? '−' : '') . Money::format(abs((int) $l['amount_pence'])) ?></td><td class="meta"><?= htmlspecialchars((string) $l['provider_reference']) ?></td>
      <td><?= htmlspecialchars($l['actor']) ?></td><td><?= htmlspecialchars((string) $l['reason']) ?></td></tr>
  <?php endforeach; ?></tbody></table>

  <h2>Disputes</h2>
  <?php if (!$disputes): ?><p class="meta">None.</p><?php else: ?><ul>
    <?php foreach ($disputes as $d): ?><li><a href="/disputes/<?= (int) $d['id'] ?>">#<?= (int) $d['id'] ?></a> — <?= htmlspecialchars($d['source'] === 'chargeback' ? 'Card chargeback' : $d['reason']) ?> — <?= htmlspecialchars($d['status']) ?></li><?php endforeach; ?>
  </ul><?php endif; ?>

  <h2>Booking history</h2>
  <ol class="timeline">
    <?php foreach ($timeline as $e): ?>
      <li><span class="timeline-when"><?= htmlspecialchars($e['created_at']) ?> UTC</span>
        <?= htmlspecialchars(($e['from_status'] ? $e['from_status'] . ' → ' : '') . $e['to_status'] . ' by ' . $e['actor_role'] . ($e['note'] ? ' — ' . $e['note'] : '')) ?></li>
    <?php endforeach; ?>
  </ol>

  <h2>Audit log for this booking</h2>
  <?php $entries = $audit; include __DIR__ . '/_audit_table.php'; ?>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Admin: booking';
include dirname(__DIR__) . '/layout.php';

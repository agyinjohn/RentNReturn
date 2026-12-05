<?php
use App\Booking\BookingStatus;
use App\Booking\Money;
use App\Verification\TrustBadge;

ob_start();
$currentUser = $user;
$adminSection = 'users';
?>
<div class="wrap admin-page">
  <h1 class="page-title"><?= htmlspecialchars($person['email']) ?> <?= TrustBadge::html(TrustBadge::earned($person)) ?></h1>
  <?php include __DIR__ . '/_header.php'; ?>
  <dl class="rental-facts">
    <dt>Legal name</dt><dd><?= htmlspecialchars($person['name']) ?></dd>
    <dt>Public name</dt><dd><?= htmlspecialchars(TrustBadge::publicName($person)) ?></dd>
    <dt>Role</dt><dd><?= htmlspecialchars($person['role']) ?></dd>
    <dt>Joined</dt><dd><?= htmlspecialchars($person['created_at']) ?></dd>
    <dt>Email verified</dt><dd><?= htmlspecialchars($person['email_verified_at'] ?? 'no') ?></dd>
    <dt>Mobile verified</dt><dd><?= $person['phone_verified_at'] ? htmlspecialchars($person['phone'] . ' at ' . $person['phone_verified_at']) : 'no' ?></dd>
    <dt>Identity verified</dt><dd><?= htmlspecialchars($person['identity_verified_at'] ?? 'no') ?></dd>
    <dt>Status</dt><dd><?= $person['suspended_at'] ? '<span class="status-badge status-alert">Suspended</span> ' . htmlspecialchars($person['suspended_at'] . ' — ' . $person['suspension_reason']) : 'Active' ?></dd>
  </dl>

  <h2>Actions</h2>
  <?php if ($person['suspended_at']): ?>
    <?php $action = '/admin/users/' . (int) $person['id'] . '/unsuspend'; $label = 'Lift suspension'; $danger = false; include __DIR__ . '/_reason_form.php'; ?>
  <?php else: ?>
    <?php $action = '/admin/users/' . (int) $person['id'] . '/suspend'; $label = 'Suspend account (signs them out)'; $danger = true; include __DIR__ . '/_reason_form.php'; ?>
  <?php endif; ?>
  <?php if ($person['identity_verified_at']): ?>
    <?php $action = '/admin/users/' . (int) $person['id'] . '/withdraw-identity'; $label = 'Withdraw identity verification'; $danger = true; include __DIR__ . '/_reason_form.php'; ?>
  <?php endif; ?>

  <h2>Verification history</h2>
  <table class="admin-table"><thead><tr><th>When</th><th>Type</th><th>Provider</th><th>Status</th><th>Reference / detail</th></tr></thead><tbody>
  <?php foreach ($verifications as $v): ?>
    <tr><td><?= htmlspecialchars($v['created_at']) ?></td><td><?= htmlspecialchars($v['type']) ?></td><td><?= htmlspecialchars($v['provider']) ?></td>
      <td><?= htmlspecialchars($v['status']) ?></td><td><?= htmlspecialchars(trim(($v['provider_reference'] ?? '') . ' ' . ($v['detail'] ?? ''))) ?></td></tr>
  <?php endforeach; ?></tbody></table>

  <h2>Listings</h2>
  <ul><?php foreach ($listings as $l): ?><li><a href="/listings/<?= htmlspecialchars($l['slug']) ?>"><?= htmlspecialchars($l['title']) ?></a> — <?= Money::format((int) $l['price_daily_pence']) ?>/day <?= $l['published'] ? '' : '(draft)' ?></li><?php endforeach; ?></ul>

  <h2>Bookings</h2>
  <table class="admin-table"><thead><tr><th>#</th><th>As</th><th>Item</th><th>Dates</th><th>Total</th><th>Status</th></tr></thead><tbody>
  <?php foreach ($bookings as $b): ?>
    <tr><td><a href="/admin/bookings/<?= (int) $b['id'] ?>">#<?= (int) $b['id'] ?></a></td><td><?= htmlspecialchars($b['role']) ?></td><td><?= htmlspecialchars($b['title']) ?></td>
      <td><?= htmlspecialchars($b['start_date'] . ' → ' . $b['end_date']) ?></td><td><?= Money::format((int) $b['total_pence']) ?></td><td><?= htmlspecialchars(BookingStatus::label($b['status'])) ?></td></tr>
  <?php endforeach; ?></tbody></table>

  <h2>Audit log for this user</h2>
  <?php $entries = $audit; include __DIR__ . '/_audit_table.php'; ?>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Admin: user';
include dirname(__DIR__) . '/layout.php';

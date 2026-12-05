<?php
ob_start();
$currentUser = $user;
$adminSection = 'disputes';
?>
<div class="wrap admin-page">
  <h1 class="page-title">Disputes</h1>
  <?php include __DIR__ . '/_header.php'; ?>
  <p>
    <?php foreach (['open' => 'Open', 'resolved' => 'Resolved', 'won' => 'Chargebacks won', 'lost' => 'Chargebacks lost', 'all' => 'All'] as $s => $label): ?>
      <a href="/admin/disputes?status=<?= $s ?>" class="btn btn-sm <?= $status === $s ? 'btn-primary' : 'btn-ghost' ?>"><?= $label ?></a>
    <?php endforeach; ?>
  </p>
  <table class="admin-table">
    <thead><tr><th>#</th><th>Item</th><th>Type</th><th>Opened by</th><th>Reason</th><th>Status</th><th>Opened</th></tr></thead>
    <tbody>
    <?php foreach ($disputeRows as $d): ?>
      <tr>
        <td><a href="/disputes/<?= (int) $d['id'] ?>">#<?= (int) $d['id'] ?></a></td>
        <td><a href="/admin/bookings/<?= (int) $d['booking_id'] ?>"><?= htmlspecialchars($d['title']) ?></a></td>
        <td><?= $d['source'] === 'chargeback' ? 'Card chargeback' : 'Renter/owner' ?></td>
        <td><?= htmlspecialchars($d['opened_by_role']) ?></td>
        <td><?= htmlspecialchars(\App\Disputes\DisputeService::REASONS[$d['reason']] ?? $d['reason']) ?></td>
        <td><?= htmlspecialchars($d['status']) ?></td>
        <td><?= htmlspecialchars($d['created_at']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Admin: disputes';
include dirname(__DIR__) . '/layout.php';

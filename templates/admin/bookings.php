<?php
use App\Booking\BookingStatus;
use App\Booking\Money;

ob_start();
$currentUser = $user;
$adminSection = 'bookings';
?>
<div class="wrap admin-page">
  <h1 class="page-title">Bookings</h1>
  <?php include __DIR__ . '/_header.php'; ?>
  <form method="get" action="/admin/bookings" class="admin-search">
    <select name="status"><option value="">All statuses</option>
      <?php foreach (BookingStatus::ALL as $s): ?><option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= htmlspecialchars(BookingStatus::label($s)) ?></option><?php endforeach; ?>
    </select>
    <button class="btn btn-secondary btn-sm">Filter</button>
  </form>
  <table class="admin-table">
    <thead><tr><th>#</th><th>Item</th><th>Renter / owner</th><th>Dates</th><th>Total</th><th>Booking</th><th>Payment</th><th>Payout</th></tr></thead>
    <tbody>
    <?php foreach ($bookings as $b): ?>
      <tr>
        <td><a href="/admin/bookings/<?= (int) $b['id'] ?>">#<?= (int) $b['id'] ?></a></td>
        <td><?= htmlspecialchars($b['title']) ?></td>
        <td><?= htmlspecialchars($b['renter_email']) ?><br><span class="meta"><?= htmlspecialchars($b['owner_email']) ?></span></td>
        <td><?= htmlspecialchars($b['start_date'] . ' → ' . $b['end_date']) ?></td>
        <td><?= Money::format((int) $b['total_pence']) ?></td>
        <td><span class="status-badge status-<?= BookingStatus::tone($b['status']) ?>"><?= htmlspecialchars(BookingStatus::label($b['status'])) ?></span></td>
        <td><?= htmlspecialchars((string) ($b['payment_status'] ?? '—')) ?></td>
        <td><?= htmlspecialchars((string) ($b['payout_status'] ?? '—')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Admin: bookings';
include dirname(__DIR__) . '/layout.php';

<?php
use App\Booking\Money;

ob_start();
$currentUser = $user;
$adminSection = 'listings';
?>
<div class="wrap admin-page">
  <h1 class="page-title">Listings</h1>
  <?php include __DIR__ . '/_header.php'; ?>
  <form method="get" action="/admin/listings" class="admin-search"><input type="search" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Search title or owner email"><button class="btn btn-secondary btn-sm">Search</button></form>
  <table class="admin-table">
    <thead><tr><th>#</th><th>Title</th><th>Owner</th><th>Price</th><th>Photos</th><th>Status</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach ($listings as $l): ?>
      <tr>
        <td><?= (int) $l['id'] ?></td>
        <td><a href="/listings/<?= htmlspecialchars($l['slug']) ?>"><?= htmlspecialchars($l['title']) ?></a></td>
        <td><a href="/admin/users/<?= (int) $l['owner_id'] ?>"><?= htmlspecialchars($l['owner_email']) ?></a></td>
        <td><?= Money::format((int) $l['price_daily_pence']) ?>/day</td>
        <td><?= (int) $l['photos'] ?></td>
        <td><?= $l['published'] ? 'Published' : 'Draft' ?></td>
        <td><?php if ($l['published']): $action = '/admin/listings/' . (int) $l['id'] . '/unpublish'; $label = 'Unpublish'; $danger = true; include __DIR__ . '/_reason_form.php'; endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Admin: listings';
include dirname(__DIR__) . '/layout.php';

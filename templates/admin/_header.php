<?php
/** Shared admin page header: sub-navigation and flash messages. Expects $adminSection, $success, $error. */
$adminLinks = ['' => 'Overview', 'disputes' => 'Disputes', 'bookings' => 'Bookings', 'users' => 'Users', 'listings' => 'Listings', 'audit' => 'Audit log'];
?>
<div class="admin-bar">
  <strong>Admin</strong>
  <?php foreach ($adminLinks as $path => $label): ?>
    <a href="/admin<?= $path !== '' ? '/' . $path : '' ?>" class="<?= ($adminSection ?? '') === $path ? 'active' : '' ?>"><?= htmlspecialchars($label) ?></a>
  <?php endforeach; ?>
</div>
<?php if (!empty($success)): ?>
  <div class="form-success"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>
<?php if (!empty($error)): ?>
  <div class="form-error"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

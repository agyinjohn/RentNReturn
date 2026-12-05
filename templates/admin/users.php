<?php
ob_start();
$currentUser = $user;
$adminSection = 'users';
$tick = static fn ($v): string => $v ? '✓' : '–';
?>
<div class="wrap admin-page">
  <h1 class="page-title">Users</h1>
  <?php include __DIR__ . '/_header.php'; ?>
  <form method="get" action="/admin/users" class="admin-search"><input type="search" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Search email or name"><button class="btn btn-secondary btn-sm">Search</button></form>
  <table class="admin-table">
    <thead><tr><th>#</th><th>Email</th><th>Name</th><th>Email</th><th>Mobile</th><th>ID</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
      <tr>
        <td><a href="/admin/users/<?= (int) $u['id'] ?>"><?= (int) $u['id'] ?></a></td>
        <td><a href="/admin/users/<?= (int) $u['id'] ?>"><?= htmlspecialchars($u['email']) ?></a><?= $u['role'] === 'admin' ? ' <span class="status-badge status-active">admin</span>' : '' ?></td>
        <td><?= htmlspecialchars($u['name']) ?></td>
        <td><?= $tick($u['email_verified_at']) ?></td><td><?= $tick($u['phone_verified_at']) ?></td><td><?= $tick($u['identity_verified_at']) ?></td>
        <td><?= $u['suspended_at'] ? '<span class="status-badge status-alert">Suspended</span>' : 'Active' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Admin: users';
include dirname(__DIR__) . '/layout.php';

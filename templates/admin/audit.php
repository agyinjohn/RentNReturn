<?php
ob_start();
$currentUser = $user;
$adminSection = 'audit';
?>
<div class="wrap admin-page">
  <h1 class="page-title">Audit log</h1>
  <?php include __DIR__ . '/_header.php'; ?>
  <p class="meta">Every admin and operator action, newest first. This log is append-only.</p>
  <?php include __DIR__ . '/_audit_table.php'; ?>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Admin: audit log';
include dirname(__DIR__) . '/layout.php';

<?php
ob_start();
$currentUser = $user;
?>
<div class="wrap" style="padding: 32px 20px;">
  <h1 class="page-title">Disputes</h1>
  <?php if (!$disputes): ?>
    <p class="meta">You have no disputes. If something goes wrong with a booking, use "Report a problem" on the booking page.</p>
  <?php else: ?>
    <ul class="req-list">
      <?php foreach ($disputes as $d): ?>
        <li><div><strong><a href="/disputes/<?= (int) $d['id'] ?>">#<?= (int) $d['id'] ?> — <?= htmlspecialchars($d['listing_title']) ?></a></strong><br>
          <span class="meta"><?= htmlspecialchars(\App\Disputes\DisputeService::REASONS[$d['reason']] ?? $d['reason']) ?> — <?= htmlspecialchars($d['status']) ?> — opened <?= htmlspecialchars($d['created_at']) ?></span></div></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Disputes';
include dirname(__DIR__) . '/layout.php';

<?php
use App\Booking\Money;

/** @var array $dispute @var array $thread @var int $refundable */
ob_start();
$currentUser = $user;
$isAdmin = $dispute['viewer_role'] === 'admin';
$uk = static fn (string $ts): string => (new DateTimeImmutable($ts, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/London'))->format('j M Y, H:i');
$statusLabel = ['open' => 'Open — under review', 'resolved' => 'Resolved', 'won' => 'Chargeback won', 'lost' => 'Chargeback lost'][$dispute['status']] ?? $dispute['status'];
?>
<div class="wrap" style="padding: 32px 20px; max-width: 860px;">
  <p><a href="<?= $isAdmin ? '/admin/disputes' : '/rentals/' . (int) $dispute['rental_request_id'] ?>">← <?= $isAdmin ? 'All disputes' : 'Back to the booking' ?></a></p>
  <h1 class="page-title">Dispute #<?= (int) $dispute['id'] ?>: <?= htmlspecialchars($dispute['listing_title']) ?></h1>
  <?php if (!empty($success)): ?><div class="form-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
  <?php if (!empty($error)): ?><div class="form-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

  <div class="card"><div class="card-body">
    <p><span class="status-badge status-<?= $dispute['status'] === 'open' ? 'alert' : 'done' ?>"><?= htmlspecialchars($statusLabel) ?></span></p>
    <dl class="rental-facts">
      <dt>Type</dt><dd><?= $dispute['source'] === 'chargeback' ? 'Card chargeback (raised with the renter\'s bank)' : 'Opened by the ' . htmlspecialchars($dispute['opened_by_role']) ?></dd>
      <dt>Problem</dt><dd><?= htmlspecialchars($reasons[$dispute['reason']] ?? $dispute['reason']) ?></dd>
      <dt>Rental</dt><dd><?= htmlspecialchars($dispute['start_date'] . ' to ' . $dispute['end_date']) ?></dd>
      <?php if ($dispute['requested_amount_pence'] !== null): ?><dt>Amount asked for</dt><dd><?= Money::format((int) $dispute['requested_amount_pence']) ?></dd><?php endif; ?>
      <dt>Opened</dt><dd><?= htmlspecialchars($uk($dispute['created_at'])) ?></dd>
      <?php if ($dispute['decision']): ?>
        <dt>Decision</dt><dd><strong><?= htmlspecialchars($decisions[$dispute['decision']] ?? str_replace('_', ' ', $dispute['decision'])) ?></strong>
          <?= (int) $dispute['resolved_amount_pence'] > 0 ? '— ' . Money::format((int) $dispute['resolved_amount_pence']) : '' ?></dd>
      <?php endif; ?>
    </dl>
    <p><?= nl2br(htmlspecialchars($dispute['description'])) ?></p>
    <?php if ($dispute['decision_note']): ?><div class="form-notice"><strong>RentNReturn's decision:</strong> <?= nl2br(htmlspecialchars($dispute['decision_note'])) ?></div><?php endif; ?>
  </div></div>

  <h2>Photos</h2>
  <?php if (!$thread['evidence']): ?><p class="meta">No photos yet.</p><?php else: ?>
    <div class="evidence-grid">
      <?php foreach ($thread['evidence'] as $ev): ?>
        <figure>
          <a href="/disputes/<?= (int) $dispute['id'] ?>/evidence/<?= (int) $ev['id'] ?>"><img src="/disputes/<?= (int) $dispute['id'] ?>/evidence/<?= (int) $ev['id'] ?>" alt="Evidence photo"></a>
          <figcaption class="meta">From the <?= htmlspecialchars($ev['uploader_role']) ?><?= $ev['note'] ? ': ' . htmlspecialchars($ev['note']) : '' ?></figcaption>
        </figure>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <h2>Messages</h2>
  <ol class="timeline">
    <?php foreach ($thread['messages'] as $m): ?>
      <li><span class="timeline-when"><?= htmlspecialchars($uk($m['created_at'])) ?> — <?= $m['author_role'] === 'admin' ? 'RentNReturn' : htmlspecialchars(($m['author_name'] ?? '') . ' (' . $m['author_role'] . ')') ?></span>
        <?= nl2br(htmlspecialchars($m['body'])) ?></li>
    <?php endforeach; ?>
    <?php if (!$thread['messages']): ?><li class="meta">No messages yet.</li><?php endif; ?>
  </ol>

  <?php if ($dispute['status'] === 'open' && $dispute['source'] === 'user'): ?>
    <div class="card" style="margin-top: 20px;"><div class="card-body">
      <form method="post" action="/disputes/<?= (int) $dispute['id'] ?>/messages">
        <?= \App\Security::csrfField() ?>
        <div class="form-group"><label for="body">Add a message</label><textarea id="body" name="body" required maxlength="5000"></textarea></div>
        <button type="submit" class="btn btn-secondary btn-sm">Send</button>
      </form>
      <form method="post" action="/disputes/<?= (int) $dispute['id'] ?>/evidence" enctype="multipart/form-data" style="margin-top: 16px;">
        <?= \App\Security::csrfField() ?>
        <div class="form-group"><label for="photo">Add a photo</label><input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp" required>
          <input type="text" name="note" maxlength="255" placeholder="What does it show? (optional)" style="margin-top: 6px;"></div>
        <button type="submit" class="btn btn-secondary btn-sm">Upload photo</button>
        <p class="form-hint">Photos are private: only the renter, the owner and RentNReturn can see them.</p>
      </form>
    </div></div>

    <?php if ($isAdmin): ?>
      <div class="card admin-decision" style="margin-top: 20px;"><div class="card-body">
        <h2 style="margin-top: 0;">Decision (admin)</h2>
        <p class="meta">Refundable: <?= Money::format($refundable) ?>. A refund reduces the owner's payout in proportion; "full refund" cancels it.
          The payout hold is lifted when you decide. Both parties see your explanation. This is recorded in the audit log.</p>
        <form method="post" action="/admin/disputes/<?= (int) $dispute['id'] ?>/resolve">
          <?= \App\Security::csrfField() ?>
          <div class="form-group"><label for="decision">Decision</label>
            <select id="decision" name="decision" required><option value="">Choose…</option>
              <?php foreach ($decisions as $key => $label): ?><option value="<?= $key ?>"><?= htmlspecialchars($label) ?></option><?php endforeach; ?></select></div>
          <div class="form-group"><label for="amount">Partial refund amount</label><input type="text" id="amount" name="amount" inputmode="decimal" placeholder="Only for a partial refund, e.g. 10.00"></div>
          <div class="form-group"><label for="note">Explanation for both parties</label><textarea id="note" name="note" required minlength="10"></textarea></div>
          <button type="submit" class="btn btn-primary">Record decision</button>
        </form>
      </div></div>
    <?php endif; ?>
  <?php elseif ($dispute['source'] === 'chargeback' && $dispute['status'] === 'open'): ?>
    <div class="form-notice">This is a card chargeback: respond with evidence in the Stripe dashboard. The owner's payout is held until it is closed.</div>
  <?php endif; ?>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Dispute #' . (int) $dispute['id'];
include dirname(__DIR__) . '/layout.php';

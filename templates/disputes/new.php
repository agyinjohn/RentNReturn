<?php
use App\Booking\Money;

/** @var array $rental @var array $reasons @var int $maxPence */
ob_start();
$currentUser = $user;
?>
<div class="wrap" style="padding: 32px 20px; max-width: 720px;">
  <p><a href="/rentals/<?= (int) $rental['id'] ?>">← Back to the booking</a></p>
  <h1 class="page-title">Report a problem</h1>
  <p class="meta"><?= htmlspecialchars($rental['listing_title']) ?>, <?= htmlspecialchars($rental['start_date']) ?> to <?= htmlspecialchars($rental['end_date']) ?></p>
  <?php if (!empty($error)): ?><div class="form-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <div class="form-notice">
    RentNReturn will review what happened. While the dispute is open, the booking is paused and the owner's payout is held.
    Please try to sort things out with the other person first — you can add messages and photos once the dispute is open.
  </div>
  <div class="card"><div class="card-body">
    <form method="post" action="/rentals/<?= (int) $rental['id'] ?>/dispute">
      <?= \App\Security::csrfField() ?>
      <div class="form-group">
        <label for="reason">What is the problem?</label>
        <select id="reason" name="reason" required>
          <option value="">Choose…</option>
          <?php foreach ($reasons as $key => $label): ?><option value="<?= $key ?>"><?= htmlspecialchars($label) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label for="description">What happened?</label>
        <textarea id="description" name="description" required minlength="20" maxlength="5000" placeholder="Dates, what you expected, what happened, anything you have already tried"></textarea>
      </div>
      <?php if ($maxPence > 0): ?>
        <div class="form-group">
          <label for="requested_amount">Amount you think should be refunded (optional)</label>
          <input type="text" id="requested_amount" name="requested_amount" inputmode="decimal" placeholder="e.g. 15.00 — up to <?= Money::format($maxPence) ?>">
        </div>
      <?php endif; ?>
      <button type="submit" class="btn btn-primary">Open dispute</button>
    </form>
  </div></div>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Report a problem';
include dirname(__DIR__) . '/layout.php';

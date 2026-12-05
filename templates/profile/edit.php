<?php
use App\Verification\TrustBadge;

/** @var array $user @var ?array $identityCheck @var bool $identityAvailable @var bool $badge @var string $publicName @var ?string $maskedPhone */
ob_start();
$currentUser = $user ?? null;
$identityStatus = $identityCheck['status'] ?? null;
$tick = static fn (bool $ok): string => $ok ? '<span class="verify-yes">✓ Verified</span>' : '<span class="verify-no">Not verified</span>';
?>
<div class="wrap" style="padding: 40px 20px; max-width: 760px;">
  <h1 class="page-title">Profile</h1>
  <?php if (!empty($success)): ?>
    <div class="form-success"><?= htmlspecialchars($success) ?></div>
  <?php endif; ?>
  <?php if (!empty($error)): ?>
    <div class="form-error"><?= htmlspecialchars($error) ?></div>
  <?php endif; ?>

  <div class="card" style="margin-bottom: 24px;">
    <div class="card-body">
      <h2 style="margin-top: 0;">Verification</h2>
      <p>
        <?php if ($badge): ?>
          <?= TrustBadge::html(true) ?> Your public profile shows the badge.
        <?php else: ?>
          The <strong>RentNReturn Verified ✓</strong> badge appears on your listings and profile once your email, mobile number and identity are all verified.
        <?php endif; ?>
      </p>
      <ul class="verify-list">
        <li>
          <span><strong>Email</strong><br><span class="meta"><?= htmlspecialchars($user['email']) ?> (private)</span></span>
          <span><?= $tick(!empty($user['email_verified_at'])) ?>
            <?php if (empty($user['email_verified_at'])): ?><a href="/verify-email" class="btn btn-secondary btn-sm">Verify</a><?php endif; ?>
          </span>
        </li>
        <li>
          <span><strong>Mobile number</strong><br><span class="meta"><?= $maskedPhone ? htmlspecialchars($maskedPhone) . ' (private)' : 'UK mobile, verified by text message' ?></span></span>
          <span><?= $tick(!empty($user['phone_verified_at'])) ?>
            <a href="/verify/phone" class="btn btn-secondary btn-sm"><?= $maskedPhone ? 'Change' : 'Verify' ?></a>
          </span>
        </li>
        <li>
          <span><strong>Identity</strong><br><span class="meta">
            <?php if (!empty($user['identity_verified_at'])): ?>
              Checked by our verification partner. Your documents are not stored by RentNReturn.
            <?php elseif ($identityStatus === 'pending' && ($_GET['identity'] ?? '') === 'returned'): ?>
              Thanks — we're waiting for the result of your check. This usually takes a minute or two; refresh this page.
            <?php elseif ($identityStatus === 'pending'): ?>
              Check started — finish it on our partner's page, or start again.
            <?php elseif (in_array($identityStatus, ['failed', 'expired', 'withdrawn'], true)): ?>
              Your last check did not complete (<?= htmlspecialchars($identityStatus) ?>). You can try again.
            <?php elseif (!$identityAvailable): ?>
              Identity checks are coming soon.
            <?php else: ?>
              A quick photo ID and selfie check with our verification partner.
            <?php endif; ?>
          </span></span>
          <span><?= $tick(!empty($user['identity_verified_at'])) ?>
            <?php if (empty($user['identity_verified_at']) && $identityAvailable): ?>
              <form method="post" action="/verify/identity" style="display:inline;">
                <?= \App\Security::csrfField() ?>
                <button type="submit" class="btn btn-secondary btn-sm"><?= $identityStatus ? 'Try again' : 'Verify' ?></button>
              </form>
            <?php endif; ?>
          </span>
        </li>
      </ul>
    </div>
  </div>

  <div class="card">
    <div class="card-body">
      <h2 style="margin-top: 0;">Your details</h2>
      <form method="post" action="/profile">
        <?= \App\Security::csrfField() ?>
        <div class="form-group">
          <label for="display_name">Public display name</label>
          <input type="text" id="display_name" name="display_name" maxlength="40" value="<?= htmlspecialchars($user['display_name'] ?? '') ?>" placeholder="<?= htmlspecialchars(TrustBadge::publicName(['name' => $user['name']])) ?>">
          <p class="form-hint">Shown on your listings and <a href="/people/<?= (int) $user['id'] ?>">public profile</a> as “<?= htmlspecialchars($publicName) ?>”. Leave blank to use your first name. No phone numbers or web addresses.</p>
        </div>
        <div class="form-group">
          <label for="name">Full name (private)</label>
          <input type="text" id="name" name="name" required value="<?= htmlspecialchars($user['name'] ?? '') ?>">
          <p class="form-hint">Never shown publicly.</p>
        </div>
        <div class="form-group">
          <label for="contact_preference">Contact preference</label>
          <select id="contact_preference" name="contact_preference">
            <option value="email" <?= ($user['contact_preference'] ?? '') === 'email' ? 'selected' : '' ?>>Email</option>
            <option value="phone" <?= ($user['contact_preference'] ?? '') === 'phone' ? 'selected' : '' ?>>Phone</option>
            <option value="both" <?= ($user['contact_preference'] ?? '') === 'both' ? 'selected' : '' ?>>Both</option>
          </select>
        </div>
        <button type="submit" class="btn btn-primary">Save</button>
      </form>
    </div>
  </div>
</div>
<div class="wrap" style="padding: 0 20px 40px; max-width: 760px;">
  <div class="card" style="margin-bottom: 24px;">
    <div class="card-body">
      <h2 style="margin-top: 0;">Messages</h2>
      <p class="meta">Booking emails (requests, approvals, payments, handover, returns, refunds and payouts) are always sent: they are needed to run your bookings.</p>
      <form method="post" action="/profile/notifications">
        <?= \App\Security::csrfField() ?>
        <label class="check-row"><input type="checkbox" name="notify_sms" value="1" <?= !empty($user['notify_sms']) ? 'checked' : '' ?> <?= empty($user['phone_verified_at']) ? 'disabled' : '' ?>>
          Also text me when a booking is approved and when it is paid<?= empty($user['phone_verified_at']) ? ' (verify your mobile first)' : '' ?></label>
        <label class="check-row"><input type="checkbox" name="marketing" value="1" <?= !empty($user['marketing_opt_in_at']) ? 'checked' : '' ?>>
          Send me occasional news and tips from RentNReturn</label>
        <button type="submit" class="btn btn-secondary btn-sm">Save message preferences</button>
      </form>
    </div>
  </div>

  <div class="card" style="margin-bottom: 24px;">
    <div class="card-body">
      <h2 style="margin-top: 0;">Change email address</h2>
      <?php if (!empty($user['pending_email'])): ?><p class="form-notice">Waiting for you to confirm <?= htmlspecialchars($user['pending_email']) ?> — check that inbox.</p><?php endif; ?>
      <form method="post" action="/profile/email">
        <?= \App\Security::csrfField() ?>
        <div class="form-group"><label for="new_email">New email address</label><input type="email" id="new_email" name="new_email" required autocomplete="email"></div>
        <div class="form-group"><label for="email_password">Current password</label><input type="password" id="email_password" name="password" required autocomplete="current-password"></div>
        <button type="submit" class="btn btn-secondary btn-sm">Send confirmation link</button>
        <p class="form-hint">We email a link to the new address; your email changes when you click it, and we let your old address know.</p>
      </form>
    </div>
  </div>

  <div class="card" style="margin-bottom: 24px;">
    <div class="card-body">
      <h2 style="margin-top: 0;">Your data</h2>
      <p>Download a copy of everything RentNReturn holds about you (account, listings, bookings, payments, messages).</p>
      <p><a href="/profile/export" class="btn btn-secondary btn-sm">Download my data</a></p>
    </div>
  </div>

  <div class="card danger-zone">
    <div class="card-body">
      <h2 style="margin-top: 0;">Close your account</h2>
      <p class="meta">We remove your personal details and listing photos, and unpublish your listings. Records of past bookings and payments are kept, without your name, for as long as the law requires.
        You can't close your account while a booking, payout or dispute is still in progress.</p>
      <form method="post" action="/profile/close">
        <?= \App\Security::csrfField() ?>
        <div class="form-group"><label for="confirm_close">Type CLOSE to confirm</label><input type="text" id="confirm_close" name="confirm" required pattern="CLOSE" autocomplete="off"></div>
        <div class="form-group"><label for="close_password">Password</label><input type="password" id="close_password" name="password" required autocomplete="current-password"></div>
        <button type="submit" class="btn btn-danger btn-sm">Close my account</button>
      </form>
    </div>
  </div>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Profile';
include dirname(__DIR__) . '/layout.php';

<?php
/** A one-click admin action that requires a reason. Expects $action (URL), $label, optional $danger, $extraFields (HTML). */
?>
<form method="post" action="<?= htmlspecialchars($action) ?>" class="admin-action">
  <?= \App\Security::csrfField() ?>
  <?= $extraFields ?? '' ?>
  <input type="text" name="reason" required minlength="5" maxlength="500" placeholder="Reason (recorded in the audit log)">
  <button type="submit" class="btn <?= !empty($danger) ? 'btn-danger' : 'btn-secondary' ?> btn-sm"><?= htmlspecialchars($label) ?></button>
</form>

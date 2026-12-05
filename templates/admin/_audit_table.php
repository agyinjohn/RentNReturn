<?php /** Expects $entries (audit_log rows). */ ?>
<?php if (!$entries): ?><p class="meta">No admin actions recorded.</p><?php else: ?>
<table class="admin-table"><thead><tr><th>When</th><th>Who</th><th>Action</th><th>Record</th><th>Reason</th><th>Before → after</th></tr></thead><tbody>
<?php foreach ($entries as $e): ?>
  <tr>
    <td><?= htmlspecialchars($e['created_at']) ?></td><td><?= htmlspecialchars($e['actor_label']) ?></td><td><?= htmlspecialchars($e['action']) ?></td>
    <td><?= htmlspecialchars($e['entity_type'] . ' #' . $e['entity_id']) ?></td><td><?= htmlspecialchars((string) $e['reason']) ?></td>
    <td class="audit-state"><?= htmlspecialchars((string) $e['before_state']) ?><br>→ <?= htmlspecialchars((string) $e['after_state']) ?></td>
  </tr>
<?php endforeach; ?></tbody></table>
<?php endif; ?>

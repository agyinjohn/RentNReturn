<?php

declare(strict_types=1);

namespace App\Admin;

use PDO;

/**
 * Append-only record of sensitive admin/operator actions: who did what to which record, why, and the state
 * before and after. The application only ever INSERTs into audit_log.
 */
final class AuditLog
{
    public function __construct(private PDO $pdo)
    {
    }

    public function record(?int $actorUserId, string $actorLabel, string $action, string $entityType, ?int $entityId, ?string $reason, ?array $before = null, ?array $after = null, ?string $ip = null): void
    {
        $this->pdo->prepare('
            INSERT INTO audit_log (actor_user_id, actor_label, action, entity_type, entity_id, reason, before_state, after_state, ip)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $actorUserId,
            mb_substr($actorLabel, 0, 128),
            $action,
            $entityType,
            $entityId,
            $reason !== null ? mb_substr($reason, 0, 500) : null,
            $before !== null ? json_encode($before, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            $after !== null ? json_encode($after, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            $ip,
        ]);
    }

    /** @return array[] entries for one record, newest first */
    public function forEntity(string $entityType, int $entityId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM audit_log WHERE entity_type = ? AND entity_id = ? ORDER BY id DESC');
        $stmt->execute([$entityType, $entityId]);
        return $stmt->fetchAll();
    }

    /** @return array[] most recent entries */
    public function recent(int $limit = 100): array
    {
        return $this->pdo->query('SELECT * FROM audit_log ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)))->fetchAll();
    }
}

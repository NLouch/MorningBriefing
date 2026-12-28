<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\Uuid;

final class Audit
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $details */
    public function record(?int $actorId, string $event, ?string $entityType = null, ?string $entityId = null, array $details = []): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO audit_events (actor_id, event, entity_type, entity_id, correlation_id, redacted_details_json, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $actorId,
            $event,
            $entityType,
            $entityId,
            Uuid::v4(),
            json_encode($details, JSON_UNESCAPED_SLASHES),
            $this->db->now(),
        ]);
    }
}

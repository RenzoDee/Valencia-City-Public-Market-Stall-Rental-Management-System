<?php
declare(strict_types=1);

/* One row per important action. A failed write is logged but never blocks the request. */

function audit(string $action, ?int $userId, ?string $entity = null, ?int $entityId = null, array $details = []): void
{
    try {
        $stmt = db()->prepare(
            'INSERT INTO audit_log (user_id, action, entity, entity_id, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            substr($action, 0, 40),
            $entity,
            $entityId,
            $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
            client_ip(),
        ]);
    } catch (Throwable $error) {
        error_log('audit failed (' . $action . '): ' . $error->getMessage());
    }
}

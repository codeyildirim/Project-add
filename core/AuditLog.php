<?php
namespace Core;

/**
 * Security Audit Log
 *
 * Records security-relevant events to the audit_logs table.
 * Call AuditLog::record() anywhere an auditable action occurs.
 */
class AuditLog
{
    /**
     * Record a security event.
     *
     * @param string   $event      Dot-notation event name (e.g. 'admin.login.success')
     * @param int|null $actorId    ID of the acting user (null = anonymous/guest)
     * @param string   $ip         IP address of the actor
     * @param array    $detail     Additional structured context (will be JSON-encoded)
     */
    public static function record(
        string $event,
        ?int   $actorId,
        string $ip,
        array  $detail = []
    ): void {
        try {
            Database::run(
                'INSERT INTO audit_logs (event_type, actor_id, actor_ip, detail)
                 VALUES (?, ?, ?, ?)',
                [
                    $event,
                    $actorId,
                    $ip,
                    json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]
            );
        } catch (\Throwable $e) {
            // Audit log failure must never crash the application
            error_log('[AuditLog] Failed to write audit record: ' . $e->getMessage());
        }
    }

    /**
     * Fetch recent audit log entries for the admin view.
     *
     * @param int $limit Max rows to return
     */
    public static function recent(int $limit = 200): array
    {
        return Database::fetchAll(
            'SELECT al.*, u.username
             FROM audit_logs al
             LEFT JOIN users u ON u.id = al.actor_id
             ORDER BY al.id DESC
             LIMIT ?',
            [$limit]
        );
    }
}

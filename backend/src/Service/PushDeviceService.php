<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

final readonly class PushDeviceService
{
    public function __construct(private Connection $db)
    {
    }

    public function register(int $sessionId, #[\SensitiveParameter] string $token): void
    {
        $this->db->transactional(function () use ($sessionId, $token): void {
            $this->db->executeStatement('DELETE FROM push_devices WHERE access_token_id = ? AND token <> ?', [$sessionId, $token]);
            $this->db->executeStatement(<<<'SQL'
                INSERT INTO push_devices (access_token_id, token) VALUES (?, ?)
                ON CONFLICT (token) DO UPDATE SET access_token_id = EXCLUDED.access_token_id
                SQL, [$sessionId, $token]);
        });
    }

    public function unregister(int $sessionId): void
    {
        $this->db->executeStatement('DELETE FROM push_devices WHERE access_token_id = ?', [$sessionId]);
    }

    /** @return array<int, string> */
    public function forActiveUser(int $userId): array
    {
        return $this->db->fetchAllKeyValue(<<<'SQL'
            SELECT d.id, d.token FROM push_devices d
            JOIN access_tokens a ON a.id = d.access_token_id
            JOIN users u ON u.id = a.user_id
            WHERE u.id = ? AND u.active AND NOT u.blocked
            SQL, [$userId]);
    }

    /** @return array<int, string> */
    public function pending(int $userId, int $deliveryId): array
    {
        return $this->db->fetchAllKeyValue(<<<'SQL'
            SELECT d.id, d.token FROM push_devices d
            JOIN access_tokens a ON a.id = d.access_token_id
            WHERE a.user_id = ? AND NOT EXISTS (
                SELECT 1 FROM push_receipts r WHERE r.delivery_id = ? AND r.device_id = d.id
            )
            SQL, [$userId, $deliveryId]);
    }

    public function invalidate(int $deviceId, #[\SensitiveParameter] string $token): void
    {
        $this->db->executeStatement('DELETE FROM push_devices WHERE id = ? AND token = ?', [$deviceId, $token]);
    }

    public function accepted(int $deliveryId, int $deviceId): void
    {
        $this->db->executeStatement(<<<'SQL'
            WITH receipt AS (
                INSERT INTO push_receipts (delivery_id, device_id, accepted_at) VALUES (?, ?, clock_timestamp())
                ON CONFLICT DO NOTHING RETURNING delivery_id, accepted_at
            )
            UPDATE notification_deliveries d SET sent_at = r.accepted_at AT TIME ZONE 'UTC'
            FROM receipt r WHERE d.id = r.delivery_id AND d.sent_at IS NULL
            SQL, [$deliveryId, $deviceId]);
    }

    public function hasReceipt(int $deliveryId): bool
    {
        return (bool) $this->db->fetchOne('SELECT 1 FROM push_receipts WHERE delivery_id = ?', [$deliveryId]);
    }
}

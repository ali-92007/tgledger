<?php
declare(strict_types=1);

namespace App\Repo;

use App\Core\Database;

final class SettlementRepo
{
    public function __construct(private Database $db)
    {
    }

    /** @param array<string,mixed> $d */
    public function insert(array $d): int
    {
        return $this->db->insert(
            'INSERT INTO settlements (user_id, contact_id, title, tx_count, total_add, total_sub, first_at, last_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$d['user_id'], $d['contact_id'], $d['title'], $d['tx_count'], $d['total_add'], $d['total_sub'], $d['first_at'], $d['last_at'], time()]
        );
    }

    /** @return array<string,mixed>|null */
    public function find(int $userId, int $id): ?array
    {
        return $this->db->one('SELECT * FROM settlements WHERE id = ? AND user_id = ?', [$id, $userId]);
    }

    /** Newest first. @return list<array<string,mixed>> */
    public function forContact(int $userId, int $contactId, int $limit = 100): array
    {
        $limit = max(1, $limit);
        return $this->db->all(
            "SELECT * FROM settlements WHERE user_id = ? AND contact_id = ? ORDER BY id DESC LIMIT {$limit}",
            [$userId, $contactId]
        );
    }

    public function countForContact(int $userId, int $contactId): int
    {
        return (int)$this->db->val('SELECT COUNT(*) FROM settlements WHERE user_id = ? AND contact_id = ?', [$userId, $contactId]);
    }

    public function countForUser(int $userId): int
    {
        return (int)$this->db->val('SELECT COUNT(*) FROM settlements WHERE user_id = ?', [$userId]);
    }
}

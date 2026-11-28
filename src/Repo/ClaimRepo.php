<?php
declare(strict_types=1);

namespace App\Repo;

use App\Core\Database;

/** A claim = "I paid you X" made by a linked friend, waiting for the ledger owner's approval. */
final class ClaimRepo
{
    public function __construct(private Database $db)
    {
    }

    /** @param array<string,mixed> $d */
    public function create(array $d): int
    {
        return $this->db->insert(
            'INSERT INTO claims (claimant_id, owner_id, contact_id, type, amount, reason, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, \'pending\', ?)',
            [$d['claimant_id'], $d['owner_id'], $d['contact_id'], $d['type'], $d['amount'], $d['reason'], time()]
        );
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one(
            'SELECT cl.*, c.name AS contact_name FROM claims cl JOIN contacts c ON c.id = cl.contact_id WHERE cl.id = ?',
            [$id]
        );
    }

    public function pendingCount(int $ownerId): int
    {
        return (int)$this->db->val("SELECT COUNT(*) FROM claims WHERE owner_id = ? AND status = 'pending'", [$ownerId]);
    }

    public function pendingForContact(int $claimantId, int $contactId): int
    {
        return (int)$this->db->val(
            "SELECT COUNT(*) FROM claims WHERE claimant_id = ? AND contact_id = ? AND status = 'pending'",
            [$claimantId, $contactId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function pendingFor(int $ownerId): array
    {
        return $this->db->all(
            "SELECT cl.*, c.name AS contact_name FROM claims cl JOIN contacts c ON c.id = cl.contact_id
              WHERE cl.owner_id = ? AND cl.status = 'pending' ORDER BY cl.id LIMIT 20",
            [$ownerId]
        );
    }

    /** Atomically move pending → $status. False when it was already resolved. */
    public function resolve(int $id, string $status, ?int $txId = null): bool
    {
        return $this->db->exec(
            "UPDATE claims SET status = ?, tx_id = ?, resolved_at = ? WHERE id = ? AND status = 'pending'",
            [$status, $txId, time(), $id]
        ) > 0;
    }
}

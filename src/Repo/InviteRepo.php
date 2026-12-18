<?php
declare(strict_types=1);

namespace App\Repo;

use App\Core\Database;

final class InviteRepo
{
    public const TTL = 7 * 86400;

    public function __construct(private Database $db)
    {
    }

    public function create(int $ownerId, int $contactId, bool $multiPending = false): string
    {
        if (!$multiPending) {
            $this->db->exec('DELETE FROM invites WHERE contact_id = ? AND used_at IS NULL', [$contactId]);
        }
        $token = bin2hex(random_bytes(8));
        $this->db->exec(
            'INSERT INTO invites (token, owner_id, contact_id, created_at, expires_at) VALUES (?, ?, ?, ?, ?)',
            [$token, $ownerId, $contactId, time(), time() + self::TTL]
        );
        return $token;
    }

    /** Live (unused, unexpired) invite with owner/contact info. @return array<string,mixed>|null */
    public function live(string $token): ?array
    {
        return $this->db->one(
            'SELECT i.*, c.name AS contact_name, c.contact_type, c.linked_user_id, c.archived_at,
                    u.first_name, u.last_name, u.username, u.profile_name
               FROM invites i JOIN contacts c ON c.id = i.contact_id JOIN users u ON u.id = i.owner_id
              WHERE i.token = ? AND i.used_at IS NULL AND i.expires_at > ?',
            [$token, time()]
        );
    }

    public function markUsed(string $token, int $userId): bool
    {
        return $this->db->exec(
            'UPDATE invites SET used_at = ?, used_by = ? WHERE token = ? AND used_at IS NULL AND expires_at > ?',
            [time(), $userId, $token, time()]
        ) > 0;
    }

    public function revoke(string $token): void
    {
        $this->db->exec('DELETE FROM invites WHERE token = ? AND used_at IS NULL', [$token]);
    }
}

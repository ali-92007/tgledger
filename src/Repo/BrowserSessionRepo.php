<?php
declare(strict_types=1);

namespace App\Repo;

use App\Core\Database;

/** Opaque browser sessions; only SHA-256 token hashes are persisted. */
final class BrowserSessionRepo
{
    private const LIFETIME = 604800;

    public function __construct(private Database $db)
    {
    }

    public function create(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $now = time();
        $this->db->exec('DELETE FROM browser_sessions WHERE expires_at <= ?', [$now]);
        $this->db->exec(
            'INSERT INTO browser_sessions (token_hash, user_id, created_at, expires_at) VALUES (?, ?, ?, ?)',
            [hash('sha256', $token), $userId, $now, $now + self::LIFETIME]
        );
        return $token;
    }

    public function userId(string $token): ?int
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $id = $this->db->val(
            'SELECT user_id FROM browser_sessions WHERE token_hash = ? AND expires_at > ?',
            [hash('sha256', $token), time()]
        );
        return $id === null ? null : (int)$id;
    }

    public function revoke(string $tokenHash): void
    {
        $this->db->exec('DELETE FROM browser_sessions WHERE token_hash = ?', [$tokenHash]);
    }
}

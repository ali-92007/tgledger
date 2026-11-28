<?php
declare(strict_types=1);

namespace App\Repo;

use App\Core\Database;

final class UserRepo
{
    public function __construct(private Database $db)
    {
    }

    /** Create or refresh a user from a Telegram "from" object. @return array<string,mixed> */
    public function touch(array $from): array
    {
        $id = (int)$from['id'];
        $this->db->run(
            'INSERT INTO users (id, first_name, last_name, username, created_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(id) DO UPDATE SET first_name = excluded.first_name,
                last_name = excluded.last_name, username = excluded.username',
            [$id, $from['first_name'] ?? '', $from['last_name'] ?? '', $from['username'] ?? null, time()]
        );
        return $this->find($id);
    }

    /** @return array<string,mixed> */
    public function find(int $id): array
    {
        return $this->db->one('SELECT * FROM users WHERE id = ?', [$id]) ?? throw new \LogicException("user {$id}");
    }

    public function setStarted(int $id, bool $started): void
    {
        $this->db->exec('UPDATE users SET started = ? WHERE id = ?', [(int)$started, $id]);
    }

    public function setOnboarded(int $id): void
    {
        $this->db->exec('UPDATE users SET onboarded = 1 WHERE id = ?', [$id]);
    }

    public function markInvited(int $id): void
    {
        $this->db->exec('UPDATE users SET invited = 1 WHERE id = ?', [$id]);
    }

    /** @param array<string,mixed> $u */
    public static function displayName(array $u): string
    {
        $n = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
        if ($n !== '') {
            return $n;
        }
        return !empty($u['username']) ? '@' . $u['username'] : (string)$u['id'];
    }
}

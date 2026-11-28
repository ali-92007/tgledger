<?php
declare(strict_types=1);

namespace App\Repo;

use App\Core\Database;

/** Per (user, chat) conversation state for multi-step flows. */
final class StateRepo
{
    private const TTL = 1800;

    public function __construct(private Database $db)
    {
    }

    /** @return array{name:string,data:array<string,mixed>}|null */
    public function get(int $userId, int $chatId): ?array
    {
        $row = $this->db->one('SELECT name, data, expires_at FROM states WHERE user_id = ? AND chat_id = ?', [$userId, $chatId]);
        if ($row === null) {
            return null;
        }
        if ((int)$row['expires_at'] < time()) {
            $this->clear($userId, $chatId);
            return null;
        }
        return ['name' => (string)$row['name'], 'data' => json_decode((string)$row['data'], true) ?: []];
    }

    /** @param array<string,mixed> $data */
    public function set(int $userId, int $chatId, string $name, array $data = []): void
    {
        $this->db->run(
            'INSERT INTO states (user_id, chat_id, name, data, expires_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(user_id, chat_id) DO UPDATE SET name = excluded.name, data = excluded.data, expires_at = excluded.expires_at',
            [$userId, $chatId, $name, json_encode($data, JSON_UNESCAPED_UNICODE), time() + self::TTL]
        );
    }

    public function clear(int $userId, int $chatId): void
    {
        $this->db->exec('DELETE FROM states WHERE user_id = ? AND chat_id = ?', [$userId, $chatId]);
    }
}

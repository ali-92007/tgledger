<?php
declare(strict_types=1);

namespace App\Repo;

use App\Core\Database;

/** Which group/topic a user has activated the bot in (each user independently). */
final class BindingRepo
{
    public function __construct(private Database $db)
    {
    }

    public function bind(int $userId, int $chatId, int $threadId, string $title): void
    {
        $this->db->run(
            'INSERT INTO bindings (user_id, chat_id, thread_id, title, created_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(user_id, chat_id, thread_id) DO UPDATE SET title = excluded.title',
            [$userId, $chatId, $threadId, $title, time()]
        );
    }

    public function has(int $userId, int $chatId, int $threadId): bool
    {
        return $this->db->val(
            'SELECT 1 FROM bindings WHERE user_id = ? AND chat_id = ? AND thread_id = ?',
            [$userId, $chatId, $threadId]
        ) !== null;
    }

    public function anyInThread(int $chatId, int $threadId): bool
    {
        return $this->db->val('SELECT 1 FROM bindings WHERE chat_id = ? AND thread_id = ? LIMIT 1', [$chatId, $threadId]) !== null;
    }

    /** @return list<array<string,mixed>> */
    public function forUser(int $userId): array
    {
        return $this->db->all('SELECT * FROM bindings WHERE user_id = ? ORDER BY id', [$userId]);
    }

    public function unbind(int $userId, int $id): bool
    {
        return $this->db->exec('DELETE FROM bindings WHERE id = ? AND user_id = ?', [$id, $userId]) > 0;
    }

    public function unbindThread(int $userId, int $chatId, int $threadId): bool
    {
        return $this->db->exec('DELETE FROM bindings WHERE user_id = ? AND chat_id = ? AND thread_id = ?', [$userId, $chatId, $threadId]) > 0;
    }

    public function removeChat(int $chatId): void
    {
        $this->db->exec('DELETE FROM bindings WHERE chat_id = ?', [$chatId]);
    }

    public function migrateChat(int $oldId, int $newId): void
    {
        $this->db->exec('UPDATE OR IGNORE bindings SET chat_id = ? WHERE chat_id = ?', [$newId, $oldId]);
    }
}

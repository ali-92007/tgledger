<?php
declare(strict_types=1);

namespace App\Repo;

use App\Core\Database;
use App\Support\Fa;
use App\Support\Text;
use App\Support\UserError;

/** "Contacts" are the people in a user's ledger. Every query is scoped by user_id. */
final class ContactRepo
{
    public const MAX_PER_USER = 500;

    public function __construct(private Database $db)
    {
    }

    /** @return array<string,mixed> */
    public function create(int $userId, string $name): array
    {
        $name = Text::squash($name);
        if ($name === '') {
            throw new UserError('اسم نمی‌تواند خالی باشد.');
        }
        if (mb_strlen($name) > 40) {
            throw new UserError('اسم حداکثر ۴۰ حرف باشد.');
        }
        $norm = Fa::norm($name);
        if ($this->findByNorm($userId, $norm) !== null) {
            throw new UserError("«{$name}» از قبل وجود دارد.");
        }
        if ((int)$this->db->val('SELECT COUNT(*) FROM contacts WHERE user_id = ? AND archived_at IS NULL', [$userId]) >= self::MAX_PER_USER) {
            throw new UserError('به سقف تعداد افراد رسیدی.');
        }
        $id = $this->db->insert(
            'INSERT INTO contacts (user_id, name, name_norm, created_at) VALUES (?, ?, ?, ?)',
            [$userId, $name, $norm, time()]
        );
        return $this->find($userId, $id) ?? throw new \LogicException('contact insert');
    }

    /** @return array<string,mixed>|null */
    public function find(int $userId, int $id): ?array
    {
        return $this->db->one(
            'SELECT * FROM contacts WHERE id = ? AND user_id = ? AND archived_at IS NULL',
            [$id, $userId]
        );
    }

    /** @return array<string,mixed>|null */
    public function findByNorm(int $userId, string $norm): ?array
    {
        return $this->db->one(
            'SELECT * FROM contacts WHERE user_id = ? AND name_norm = ? AND archived_at IS NULL',
            [$userId, $norm]
        );
    }

    /**
     * Exact match wins; otherwise "contains" matches (a unique prefix match breaks ties).
     * @return list<array<string,mixed>>
     */
    public function search(int $userId, string $query): array
    {
        $norm = Fa::norm($query);
        if ($norm === '') {
            return [];
        }
        if ($exact = $this->findByNorm($userId, $norm)) {
            return [$exact];
        }
        $like = '%' . addcslashes($norm, '\\%_') . '%';
        $rows = $this->db->all(
            "SELECT * FROM contacts WHERE user_id = ? AND archived_at IS NULL AND name_norm LIKE ? ESCAPE '\\' ORDER BY name_norm LIMIT 10",
            [$userId, $like]
        );
        if (count($rows) > 1) {
            $prefix = array_values(array_filter($rows, static fn($r) => str_starts_with($r['name_norm'], $norm)));
            if (count($prefix) === 1) {
                return $prefix;
            }
        }
        return $rows;
    }

    /** People with balances, biggest absolute balance first. @return list<array<string,mixed>> */
    public function listWithBalance(int $userId): array
    {
        return $this->db->all(
            'SELECT c.*, COALESCE(SUM(t.delta), 0) AS balance, COUNT(t.id) AS tx_count
               FROM contacts c
               LEFT JOIN transactions t ON t.contact_id = c.id AND t.voided_at IS NULL
              WHERE c.user_id = ? AND c.archived_at IS NULL
              GROUP BY c.id
              ORDER BY ABS(COALESCE(SUM(t.delta), 0)) DESC, c.name_norm',
            [$userId]
        );
    }

    public function rename(int $userId, int $id, string $name): void
    {
        $name = Text::squash($name);
        if ($name === '' || mb_strlen($name) > 40) {
            throw new UserError('اسم نامعتبر است (۱ تا ۴۰ حرف).');
        }
        $norm = Fa::norm($name);
        $other = $this->findByNorm($userId, $norm);
        if ($other !== null && (int)$other['id'] !== $id) {
            throw new UserError("«{$name}» از قبل وجود دارد.");
        }
        $this->db->exec('UPDATE contacts SET name = ?, name_norm = ? WHERE id = ? AND user_id = ?', [$name, $norm, $id, $userId]);
    }

    public function archive(int $userId, int $id): void
    {
        $this->db->exec(
            'UPDATE contacts SET archived_at = ?, linked_user_id = NULL WHERE id = ? AND user_id = ? AND archived_at IS NULL',
            [time(), $id, $userId]
        );
    }

    public function setNotify(int $userId, int $id, bool $on): void
    {
        $this->db->exec('UPDATE contacts SET notify = ? WHERE id = ? AND user_id = ?', [(int)$on, $id, $userId]);
    }

    public function link(int $contactId, int $friendId): void
    {
        $this->db->exec('UPDATE contacts SET linked_user_id = ? WHERE id = ?', [$friendId, $contactId]);
    }

    public function unlinkByOwner(int $userId, int $id): void
    {
        $this->db->exec('UPDATE contacts SET linked_user_id = NULL WHERE id = ? AND user_id = ?', [$id, $userId]);
    }

    public function unlinkByFriend(int $friendId, int $id): bool
    {
        return $this->db->exec('UPDATE contacts SET linked_user_id = NULL WHERE id = ? AND linked_user_id = ?', [$id, $friendId]) > 0;
    }

    // ---- the friend's side -------------------------------------------------------------------

    private const SHARED_SELECT =
        'SELECT c.id, c.name, c.user_id AS owner_id, c.notify, u.first_name, u.last_name, u.username,
                COALESCE((SELECT SUM(t.delta) FROM transactions t WHERE t.contact_id = c.id AND t.voided_at IS NULL), 0) AS balance
           FROM contacts c JOIN users u ON u.id = c.user_id
          WHERE c.linked_user_id = ? AND c.archived_at IS NULL';

    /** Accounts other people share with $friendId. @return list<array<string,mixed>> */
    public function sharedFor(int $friendId): array
    {
        return $this->db->all(self::SHARED_SELECT . ' ORDER BY u.first_name, c.id', [$friendId]);
    }

    /** @return array<string,mixed>|null */
    public function findShared(int $friendId, int $contactId): ?array
    {
        return $this->db->one(self::SHARED_SELECT . ' AND c.id = ?', [$friendId, $contactId]);
    }

    /** Any contact row regardless of owner (internal use by services/listeners). */
    public function raw(int $id): ?array
    {
        return $this->db->one('SELECT * FROM contacts WHERE id = ?', [$id]);
    }
}

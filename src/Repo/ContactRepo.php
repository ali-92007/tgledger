<?php
declare(strict_types=1);

namespace App\Repo;

use App\Core\Database;
use App\Support\Fa;
use App\Support\OrganizationLogo;
use App\Support\Text;
use App\Support\UserError;

/** "Contacts" are the people in a user's ledger. Every query is scoped by user_id. */
final class ContactRepo
{
    public const MAX_PER_USER = 500;
    private const LIGHT_COLUMNS = 'id, user_id, name, name_norm, note, linked_user_id, notify, archived_at, created_at, contact_type, account_scope, invoice_note, phone, address';

    public function __construct(private Database $db)
    {
    }

    /** @return array<string,mixed> */
    public function create(
        int $userId,
        string $name,
        string $type = 'person',
        string $phone = '',
        string $address = '',
        string $logoData = '',
        string $accountScope = 'personal'
    ): array
    {
        if (!in_array($accountScope, ['personal', 'family'], true)) {
            throw new UserError('حوزه حساب نامعتبر است.');
        }
        if (!in_array($type, ['person', 'organization'], true)) {
            throw new UserError('نوع مخاطب نامعتبر است.');
        }
        $name = Text::squash($name);
        if ($name === '') {
            throw new UserError('اسم نمی‌تواند خالی باشد.');
        }
        if (mb_strlen($name) > 40) {
            throw new UserError('اسم حداکثر ۴۰ حرف باشد.');
        }
        [$phone, $address] = $this->organizationDetails($phone, $address);
        $logoData = OrganizationLogo::normalize($logoData);
        $norm = Fa::norm($name);
        if ($this->findByNorm($userId, $norm) !== null) {
            throw new UserError("«{$name}» از قبل وجود دارد.");
        }
        if ((int)$this->db->val('SELECT COUNT(*) FROM contacts WHERE user_id = ? AND archived_at IS NULL', [$userId]) >= self::MAX_PER_USER) {
            throw new UserError('به سقف تعداد افراد رسیدی.');
        }
        $id = $this->db->insert(
            'INSERT INTO contacts (user_id, name, name_norm, contact_type, account_scope, phone, address, logo_data, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$userId, $name, $norm, $type, $accountScope, $type === 'organization' ? $phone : null,
                $type === 'organization' ? $address : null, $type === 'organization' ? $logoData : null, time()]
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
            'SELECT ' . self::LIGHT_COLUMNS . ' FROM contacts WHERE user_id = ? AND name_norm = ? AND archived_at IS NULL',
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
            "SELECT " . self::LIGHT_COLUMNS . " FROM contacts WHERE user_id = ? AND archived_at IS NULL AND name_norm LIKE ? ESCAPE '\\' ORDER BY name_norm LIMIT 10",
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
    public function listWithBalance(int $userId, ?string $accountScope = null): array
    {
        $scopeSql = '';
        $params = [$userId];
        if ($accountScope !== null) {
            if (!in_array($accountScope, ['personal', 'family'], true)) {
                throw new UserError('حوزه حساب نامعتبر است.');
            }
            $scopeSql = ' AND c.account_scope = ?';
            $params[] = $accountScope;
        }
        return $this->db->all(
            'SELECT c.id, c.user_id, c.name, c.name_norm, c.note, c.linked_user_id, c.notify,
                    c.archived_at, c.created_at, c.contact_type, c.account_scope, c.invoice_note, c.phone, c.address,
                    COALESCE(SUM(t.delta), 0) AS balance, COUNT(t.id) AS tx_count,
                    CASE WHEN c.contact_type = \'organization\'
                         THEN (SELECT COUNT(*) FROM organization_members om WHERE om.contact_id = c.id)
                         ELSE (c.linked_user_id IS NOT NULL) END AS member_count
               FROM contacts c
               LEFT JOIN transactions t ON t.contact_id = c.id AND t.voided_at IS NULL
              WHERE c.user_id = ? AND c.archived_at IS NULL' . $scopeSql . '
              GROUP BY c.id
              ORDER BY ABS(COALESCE(SUM(t.delta), 0)) DESC, c.name_norm',
            $params
        );
    }

    public function setAccountScope(int $userId, int $id, string $accountScope): void
    {
        if (!in_array($accountScope, ['personal', 'family'], true)) {
            throw new UserError('حوزه حساب نامعتبر است.');
        }
        $this->db->exec(
            'UPDATE contacts SET account_scope = ? WHERE id = ? AND user_id = ?',
            [$accountScope, $id, $userId]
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
        $this->db->transaction(function () use ($userId, $id): void {
            $this->db->exec('DELETE FROM account_trustees WHERE contact_id = ? AND EXISTS (SELECT 1 FROM contacts WHERE id = ? AND user_id = ?)', [$id, $id, $userId]);
            $this->db->exec('DELETE FROM organization_members WHERE contact_id = ? AND EXISTS (SELECT 1 FROM contacts WHERE id = ? AND user_id = ?)', [$id, $id, $userId]);
            $this->db->exec('DELETE FROM invites WHERE contact_id = ? AND used_at IS NULL', [$id]);
            $this->db->exec(
                'UPDATE contacts SET archived_at = ?, linked_user_id = NULL WHERE id = ? AND user_id = ? AND archived_at IS NULL',
                [time(), $id, $userId]
            );
        });
    }

    public function setNotify(int $userId, int $id, bool $on): void
    {
        $this->db->exec('UPDATE contacts SET notify = ? WHERE id = ? AND user_id = ?', [(int)$on, $id, $userId]);
    }

    public function setInvoiceNote(int $userId, int $id, string $note): void
    {
        $contact = $this->find($userId, $id);
        if ($contact === null || $contact['contact_type'] !== 'organization') {
            throw new UserError('توضیحات فاکتور فقط برای سازمان‌ها قابل تنظیم است.');
        }
        $note = trim(str_replace(["\r\n", "\r"], "\n", $note));
        if (mb_strlen($note) > 1000) {
            throw new UserError('توضیحات پیش‌فرض فاکتور حداکثر ۱۰۰۰ نویسه باشد.');
        }
        $this->db->exec(
            'UPDATE contacts SET invoice_note = ? WHERE id = ? AND user_id = ? AND contact_type = \'organization\'',
            [$note === '' ? null : $note, $id, $userId]
        );
    }

    public function setOrganizationDetails(int $userId, int $id, string $phone, string $address): void
    {
        $contact = $this->find($userId, $id);
        if ($contact === null || $contact['contact_type'] !== 'organization') {
            throw new UserError('اطلاعات تماس فقط برای سازمان‌ها قابل تنظیم است.');
        }
        [$phone, $address] = $this->organizationDetails($phone, $address);
        $this->db->exec(
            'UPDATE contacts SET phone = ?, address = ? WHERE id = ? AND user_id = ? AND contact_type = \'organization\'',
            [$phone === '' ? null : $phone, $address === '' ? null : $address, $id, $userId]
        );
    }

    public function setOrganizationLogo(int $userId, int $id, string $logoData): void
    {
        $contact = $this->find($userId, $id);
        if ($contact === null || $contact['contact_type'] !== 'organization') {
            throw new UserError('لوگو فقط برای سازمان‌ها قابل تنظیم است.');
        }
        $this->db->exec(
            'UPDATE contacts SET logo_data = ? WHERE id = ? AND user_id = ? AND contact_type = \'organization\'',
            [OrganizationLogo::normalize($logoData), $id, $userId]
        );
    }

    /** @return array{string,string} */
    private function organizationDetails(string $phone, string $address): array
    {
        $phone = Text::squash($phone);
        $address = trim(str_replace(["\r\n", "\r"], "\n", $address));
        if (mb_strlen($phone) > 50) {
            throw new UserError('شماره تماس حداکثر ۵۰ نویسه باشد.');
        }
        if (mb_strlen($address) > 1000) {
            throw new UserError('نشانی حداکثر ۱۰۰۰ نویسه باشد.');
        }
        return [$phone, $address];
    }

    public function link(int $contactId, int $friendId): void
    {
        $this->db->exec('UPDATE contacts SET linked_user_id = ? WHERE id = ?', [$friendId, $contactId]);
    }

    public function unlinkByOwner(int $userId, int $id): void
    {
        $this->db->transaction(function () use ($userId, $id): void {
            $this->db->exec(
                'DELETE FROM account_trustees WHERE contact_id = ? AND EXISTS (
                    SELECT 1 FROM contacts WHERE id = ? AND user_id = ?
                )',
                [$id, $id, $userId]
            );
            $this->db->exec(
                'DELETE FROM organization_members WHERE contact_id = ? AND EXISTS (
                    SELECT 1 FROM contacts WHERE id = ? AND user_id = ? AND contact_type = \'organization\'
                )',
                [$id, $id, $userId]
            );
            $this->db->exec(
                'DELETE FROM invites WHERE contact_id = ? AND used_at IS NULL AND EXISTS (
                    SELECT 1 FROM contacts WHERE id = ? AND user_id = ? AND contact_type = \'organization\'
                )',
                [$id, $id, $userId]
            );
            $this->db->exec(
                'UPDATE contacts SET linked_user_id = NULL WHERE id = ? AND user_id = ? AND contact_type <> \'organization\'',
                [$id, $userId]
            );
        });
    }

    public function unlinkByFriend(int $friendId, int $id): bool
    {
        $this->db->exec('DELETE FROM account_trustees WHERE contact_id = ? AND user_id = ?', [$id, $friendId]);
        $removed = $this->db->exec('DELETE FROM organization_members WHERE contact_id = ? AND user_id = ?', [$id, $friendId]);
        return $removed > 0 || $this->db->exec('UPDATE contacts SET linked_user_id = NULL WHERE id = ? AND linked_user_id = ?', [$id, $friendId]) > 0;
    }

    public function addOrganizationMember(int $contactId, int $userId): bool
    {
        return $this->db->exec(
            'INSERT OR IGNORE INTO organization_members (contact_id, user_id, created_at) VALUES (?, ?, ?)',
            [$contactId, $userId, time()]
        ) > 0;
    }

    public function hasOrganizationMember(int $contactId, int $userId): bool
    {
        return (int)$this->db->val('SELECT COUNT(*) FROM organization_members WHERE contact_id = ? AND user_id = ?', [$contactId, $userId]) > 0;
    }

    public function removeOrganizationMember(int $ownerId, int $contactId, int $memberId): bool
    {
        return $this->db->transaction(function () use ($ownerId, $contactId, $memberId): bool {
            $removed = $this->db->exec(
                'DELETE FROM organization_members
                  WHERE contact_id = ? AND user_id = ?
                    AND EXISTS (SELECT 1 FROM contacts WHERE id = ? AND user_id = ? AND contact_type = \'organization\' AND archived_at IS NULL)',
                [$contactId, $memberId, $contactId, $ownerId]
            ) > 0;
            if ($removed) {
                $this->db->exec('DELETE FROM account_trustees WHERE contact_id = ? AND user_id = ?', [$contactId, $memberId]);
            }
            return $removed;
        });
    }

    public function setTrusted(int $ownerId, int $contactId, int $memberId, bool $trusted): void
    {
        if ($memberId === $ownerId) {
            throw new UserError('صاحب حساب نمی‌تواند خودش را به‌عنوان معتمد اضافه کند.');
        }
        $this->db->transaction(function () use ($ownerId, $contactId, $memberId, $trusted): void {
            $contact = $this->find($ownerId, $contactId);
            if ($contact === null) {
                throw new UserError('این حساب پیدا نشد.');
            }
            $isMember = $contact['contact_type'] === 'organization'
                ? $this->hasOrganizationMember($contactId, $memberId)
                : (int)($contact['linked_user_id'] ?? 0) === $memberId;
            if (!$isMember) {
                throw new UserError('فقط عضو متصل به حساب را می‌توان معتمد کرد.');
            }
            if ($trusted) {
                $this->db->exec(
                    'INSERT OR IGNORE INTO account_trustees (contact_id, user_id, created_at) VALUES (?, ?, ?)',
                    [$contactId, $memberId, time()]
                );
            } else {
                $this->db->exec(
                    'DELETE FROM account_trustees WHERE contact_id = ? AND user_id = ?',
                    [$contactId, $memberId]
                );
            }
        });
    }

    public function isTrusted(int $contactId, int $userId): bool
    {
        return (int)$this->db->val(
            'SELECT COUNT(*) FROM account_trustees WHERE contact_id = ? AND user_id = ?',
            [$contactId, $userId]
        ) > 0;
    }

    public function memberCount(int $contactId): int
    {
        $contact = $this->raw($contactId);
        if ($contact === null) {
            return 0;
        }
        return $contact['contact_type'] === 'organization'
            ? (int)$this->db->val('SELECT COUNT(*) FROM organization_members WHERE contact_id = ?', [$contactId])
            : ($contact['linked_user_id'] !== null ? 1 : 0);
    }

    /** @return list<array{id:int,first_name:string,last_name:string,username:?string,trusted:int}> */
    public function membersForOwner(int $ownerId, int $contactId): array
    {
        $contact = $this->find($ownerId, $contactId);
        if ($contact === null) {
            return [];
        }
        if ($contact['contact_type'] === 'organization') {
            return $this->db->all(
                'SELECT u.id, u.first_name, u.last_name, u.username,
                        EXISTS (SELECT 1 FROM account_trustees at WHERE at.contact_id = om.contact_id AND at.user_id = om.user_id) AS trusted
                   FROM organization_members om JOIN users u ON u.id = om.user_id
                  WHERE om.contact_id = ? ORDER BY u.first_name, u.id',
                [$contactId]
            );
        }
        if ($contact['linked_user_id'] === null) {
            return [];
        }
        return $this->db->all(
            'SELECT u.id, u.first_name, u.last_name, u.username,
                    EXISTS (SELECT 1 FROM account_trustees at WHERE at.contact_id = ? AND at.user_id = u.id) AS trusted
               FROM users u WHERE u.id = ?',
            [$contactId, (int)$contact['linked_user_id']]
        );
    }

    /** @return list<int> */
    public function shareRecipients(int $contactId): array
    {
        $rows = $this->db->all(
            'SELECT linked_user_id AS user_id FROM contacts WHERE id = ? AND linked_user_id IS NOT NULL
             UNION
             SELECT user_id FROM organization_members WHERE contact_id = ?',
            [$contactId, $contactId]
        );
        return array_map(static fn($r) => (int)$r['user_id'], $rows);
    }

    // ---- the friend's side -------------------------------------------------------------------

    private const SHARED_SELECT =
        'SELECT c.id, c.name, c.contact_type, c.user_id AS owner_id, c.notify, u.first_name, u.last_name, u.username,
                EXISTS (SELECT 1 FROM account_trustees at WHERE at.contact_id = c.id AND at.user_id = ?) AS trusted,
                COALESCE((SELECT SUM(t.delta) FROM transactions t WHERE t.contact_id = c.id AND t.voided_at IS NULL), 0) AS balance
           FROM contacts c JOIN users u ON u.id = c.user_id
          WHERE (c.linked_user_id = ? OR EXISTS (
                    SELECT 1 FROM organization_members om WHERE om.contact_id = c.id AND om.user_id = ?
                )) AND c.archived_at IS NULL';

    /** Accounts other people share with $friendId. @return list<array<string,mixed>> */
    public function sharedFor(int $friendId): array
    {
        return $this->db->all(self::SHARED_SELECT . ' ORDER BY u.first_name, c.id', [$friendId, $friendId, $friendId]);
    }

    /** @return array<string,mixed>|null */
    public function findShared(int $friendId, int $contactId): ?array
    {
        return $this->db->one(self::SHARED_SELECT . ' AND c.id = ?', [$friendId, $friendId, $friendId, $contactId]);
    }

    /** Any contact row regardless of owner (internal use by services/listeners). */
    public function raw(int $id): ?array
    {
        return $this->db->one('SELECT * FROM contacts WHERE id = ?', [$id]);
    }
}

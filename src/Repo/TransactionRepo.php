<?php
declare(strict_types=1);

namespace App\Repo;

use App\Core\Database;

final class TransactionRepo
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Which period of an account to read: null = the open (current) period, 'all' = everything,
     * int = one closed settlement.
     * @return array{0:string,1:list<int>} SQL fragment (starts with " AND ") and params
     */
    private static function scope(int|string|null $scope, string $a = 't'): array
    {
        return match (true) {
            $scope === null => [" AND {$a}.settlement_id IS NULL", []],
            $scope === 'all' => ['', []],
            default => [" AND {$a}.settlement_id = ?", [(int)$scope]],
        };
    }

    /** @param array<string,mixed> $d */
    public function insert(array $d): int
    {
        return $this->db->insert(
            'INSERT INTO transactions (user_id, contact_id, type, delta, reason, source, claim_id, ref_type, ref_id, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$d['user_id'], $d['contact_id'], $d['type'], $d['delta'], $d['reason'], $d['source'],
                $d['claim_id'], $d['ref_type'], $d['ref_id'], $d['created_by'], time()]
        );
    }

    /** @return array<string,mixed>|null */
    public function findOwned(int $userId, int $id): ?array
    {
        return $this->db->one(
            'SELECT t.*, c.name AS contact_name FROM transactions t JOIN contacts c ON c.id = t.contact_id
              WHERE t.id = ? AND t.user_id = ?',
            [$id, $userId]
        );
    }

    /** @return array<string,mixed>|null */
    public function lastActive(int $userId): ?array
    {
        return $this->db->one(
            'SELECT t.*, c.name AS contact_name FROM transactions t JOIN contacts c ON c.id = t.contact_id
              WHERE t.user_id = ? AND t.voided_at IS NULL AND t.settlement_id IS NULL ORDER BY t.id DESC LIMIT 1',
            [$userId]
        );
    }

    /** Live transaction created for a module object (plan, installment ...). @return array<string,mixed>|null */
    public function findByRef(int $userId, string $refType, int $refId): ?array
    {
        return $this->db->one(
            'SELECT * FROM transactions WHERE user_id = ? AND ref_type = ? AND ref_id = ? AND voided_at IS NULL ORDER BY id LIMIT 1',
            [$userId, $refType, $refId]
        );
    }

    public function previousIdForContact(int $contactId, int $beforeId): ?int
    {
        $id = $this->db->val(
            'SELECT id FROM transactions WHERE contact_id = ? AND id < ? ORDER BY id DESC LIMIT 1',
            [$contactId, $beforeId]
        );
        return $id === null ? null : (int)$id;
    }

    public function latestIdForContact(int $contactId): ?int
    {
        $id = $this->db->val(
            'SELECT id FROM transactions WHERE contact_id = ? ORDER BY id DESC LIMIT 1',
            [$contactId]
        );
        return $id === null ? null : (int)$id;
    }

    public function balance(int $contactId): int
    {
        return (int)$this->db->val(
            'SELECT COALESCE(SUM(delta), 0) FROM transactions WHERE contact_id = ? AND voided_at IS NULL',
            [$contactId]
        );
    }

    public function void(int $id): bool
    {
        return $this->db->exec('UPDATE transactions SET voided_at = ? WHERE id = ? AND voided_at IS NULL', [time(), $id]) > 0;
    }

    public function count(int $userId, ?int $contactId, int|string|null $scope = null, ?string $accountScope = null): int
    {
        [$sq, $sp] = self::scope($scope, 'transactions');
        $accountSql = '';
        if ($accountScope !== null) {
            if (!in_array($accountScope, ['personal', 'family'], true)) {
                throw new \App\Support\UserError('حوزه حساب نامعتبر است.');
            }
            $accountSql = ' AND EXISTS (SELECT 1 FROM contacts ac WHERE ac.id = transactions.contact_id AND ac.account_scope = ?)';
            $sp[] = $accountScope;
        }
        return (int)$this->db->val(
            'SELECT COUNT(*) FROM transactions WHERE user_id = ? AND voided_at IS NULL' . ($contactId ? ' AND contact_id = ?' : '') . $sq . $accountSql,
            array_merge($contactId ? [$userId, $contactId] : [$userId], $sp)
        );
    }

    /** Live (not voided) rows of the open period for one person. */
    public function openCount(int $contactId): int
    {
        return (int)$this->db->val(
            'SELECT COUNT(*) FROM transactions WHERE contact_id = ? AND voided_at IS NULL AND settlement_id IS NULL',
            [$contactId]
        );
    }

    /** @return array{deposits:int,withdrawals:int,deposit_count:int,withdrawal_count:int} */
    public function monthlyFlow(int $userId, int $from, int $until, string $accountScope): array
    {
        $row = $this->db->one(
            'SELECT
                COALESCE(SUM(CASE WHEN t.delta > 0 THEN t.delta ELSE 0 END), 0) AS deposits,
                COALESCE(SUM(CASE WHEN t.delta < 0 THEN -t.delta ELSE 0 END), 0) AS withdrawals,
                COALESCE(SUM(CASE WHEN t.delta > 0 THEN 1 ELSE 0 END), 0) AS deposit_count,
                COALESCE(SUM(CASE WHEN t.delta < 0 THEN 1 ELSE 0 END), 0) AS withdrawal_count
             FROM transactions t
             JOIN contacts c ON c.id = t.contact_id
             WHERE t.user_id = ? AND t.created_at >= ? AND t.created_at < ?
               AND t.voided_at IS NULL AND c.account_scope = ?',
            [$userId, $from, $until, $accountScope]
        ) ?? [];
        return [
            'deposits' => (int)($row['deposits'] ?? 0),
            'withdrawals' => (int)($row['withdrawals'] ?? 0),
            'deposit_count' => (int)($row['deposit_count'] ?? 0),
            'withdrawal_count' => (int)($row['withdrawal_count'] ?? 0),
        ];
    }

    /** Newest first, with the running balance per contact. @return list<array<string,mixed>> */
    public function page(int $userId, ?int $contactId, int $limit, int $offset, int|string|null $scope = null, ?string $accountScope = null): array
    {
        $limit = max(1, $limit);
        $offset = max(0, $offset);
        [$sq, $sp] = self::scope($scope);
        $accountSql = '';
        if ($accountScope !== null) {
            if (!in_array($accountScope, ['personal', 'family'], true)) {
                throw new \App\Support\UserError('حوزه حساب نامعتبر است.');
            }
            $accountSql = ' AND c.account_scope = ?';
            $sp[] = $accountScope;
        }
        return $this->db->all(
            "SELECT * FROM (
                SELECT t.id, t.type, t.delta, t.reason, t.source, t.created_at, t.contact_id, c.name AS contact_name,
                       SUM(t.delta) OVER (PARTITION BY t.contact_id ORDER BY t.id) AS running
                  FROM transactions t JOIN contacts c ON c.id = t.contact_id
                 WHERE t.user_id = ? AND t.voided_at IS NULL" . ($contactId ? ' AND t.contact_id = ?' : '') . $sq . $accountSql . "
             ) AS q ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}",
            array_merge($contactId ? [$userId, $contactId] : [$userId], $sp)
        );
    }

    public function countShared(int $friendId, int $contactId): int
    {
        return (int)$this->db->val(
            'SELECT COUNT(*) FROM transactions t JOIN contacts c ON c.id = t.contact_id
              WHERE c.id = ? AND c.archived_at IS NULL AND t.voided_at IS NULL AND t.settlement_id IS NULL
                AND (c.linked_user_id = ? OR EXISTS (
                    SELECT 1 FROM organization_members om WHERE om.contact_id = c.id AND om.user_id = ?
                ))',
            [$contactId, $friendId, $friendId]
        );
    }

    /** Same rows the owner sees, only reachable through an active link. @return list<array<string,mixed>> */
    public function pageShared(int $friendId, int $contactId, int $limit, int $offset): array
    {
        $limit = max(1, $limit);
        $offset = max(0, $offset);
        return $this->db->all(
            "SELECT * FROM (
                SELECT t.id, t.type, t.delta, t.reason, t.source, t.created_at, t.contact_id, c.name AS contact_name,
                       c.linked_user_id, c.archived_at,
                       SUM(t.delta) OVER (PARTITION BY t.contact_id ORDER BY t.id) AS running
                  FROM transactions t JOIN contacts c ON c.id = t.contact_id
                 WHERE t.contact_id = ? AND t.voided_at IS NULL AND t.settlement_id IS NULL AND c.archived_at IS NULL
                   AND (c.linked_user_id = ? OR EXISTS (
                       SELECT 1 FROM organization_members om WHERE om.contact_id = c.id AND om.user_id = ?
                   ))
             ) AS q ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}",
            [$contactId, $friendId, $friendId]
        );
    }

    /** Full history oldest-first including voided rows (for export). @return list<array<string,mixed>> */
    public function allForExport(int $userId, ?int $contactId, int|string|null $scope = null): array
    {
        [$sq, $sp] = self::scope($scope);
        return $this->db->all(
            'SELECT t.id, t.type, t.delta, t.reason, t.source, t.created_at, t.voided_at, t.contact_id, t.settlement_id, c.name AS contact_name
               FROM transactions t JOIN contacts c ON c.id = t.contact_id
              WHERE t.user_id = ?' . ($contactId ? ' AND t.contact_id = ?' : '') . $sq . ' ORDER BY t.id',
            array_merge($contactId ? [$userId, $contactId] : [$userId], $sp)
        );
    }

    /** Close the open period: every open row (voided ones too) moves into the settlement. */
    public function assignOpenToSettlement(int $contactId, int $settlementId): int
    {
        return $this->db->exec(
            'UPDATE transactions SET settlement_id = ? WHERE contact_id = ? AND settlement_id IS NULL',
            [$settlementId, $contactId]
        );
    }

    /** @return array{n:int,add:int,sub:int,first:?int,last:?int} totals of the open, live rows */
    public function openTotals(int $contactId): array
    {
        $r = $this->db->one(
            "SELECT COUNT(*) AS n,
                    COALESCE(SUM(CASE WHEN delta > 0 THEN delta ELSE 0 END), 0) AS add_sum,
                    COALESCE(SUM(CASE WHEN delta < 0 THEN -delta ELSE 0 END), 0) AS sub_sum,
                    MIN(created_at) AS first_at, MAX(created_at) AS last_at
               FROM transactions WHERE contact_id = ? AND voided_at IS NULL AND settlement_id IS NULL",
            [$contactId]
        ) ?? [];
        return ['n' => (int)($r['n'] ?? 0), 'add' => (int)($r['add_sum'] ?? 0), 'sub' => (int)($r['sub_sum'] ?? 0),
            'first' => isset($r['first_at']) ? (int)$r['first_at'] : null, 'last' => isset($r['last_at']) ? (int)$r['last_at'] : null];
    }
}

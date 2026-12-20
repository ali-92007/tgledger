<?php
declare(strict_types=1);

namespace App\Repo;

use App\Core\Database;
use App\Support\Jalali;

/** Installment plans (loan / cheque / debt) and their parts. Owner queries are always scoped by user_id. */
final class PlanRepo
{
    public function __construct(private Database $db)
    {
    }

    /** @param array<string,mixed> $d */
    public function insertPlan(array $d): int
    {
        return $this->db->insert(
            'INSERT INTO plans (user_id, contact_id, kind, direction, title, account_scope, total, n_parts, remind_before, shared, in_ledger, ref_no, note, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$d['user_id'], $d['contact_id'], $d['kind'], $d['direction'], $d['title'], $d['account_scope'],
                $d['total'], $d['n_parts'], $d['remind_before'], (int)$d['shared'], (int)$d['in_ledger'],
                $d['ref_no'], $d['note'], time()]
        );
    }

    public function insertPart(int $planId, int $seq, string $due, int $amount): int
    {
        return $this->db->insert(
            'INSERT INTO installments (plan_id, seq, due_date, amount) VALUES (?, ?, ?, ?)',
            [$planId, $seq, $due, $amount]
        );
    }

    private const PLAN_SELECT =
        'SELECT p.*, c.name AS contact_name, c.linked_user_id, c.contact_type,
                (SELECT COUNT(*) FROM organization_members om WHERE om.contact_id = c.id) AS member_count,
                (SELECT COUNT(*) FROM installments i WHERE i.plan_id = p.id AND i.status = \'paid\') AS paid_n,
                (SELECT COALESCE(SUM(i.amount), 0) FROM installments i WHERE i.plan_id = p.id AND i.status = \'paid\') AS paid_sum,
                (SELECT COUNT(*) FROM installments i WHERE i.plan_id = p.id AND i.status <> \'paid\') AS remaining_n,
                (SELECT COALESCE(SUM(i.amount), 0) FROM installments i WHERE i.plan_id = p.id AND i.status <> \'paid\') AS remaining_sum,
                (SELECT MIN(i.due_date) FROM installments i WHERE i.plan_id = p.id AND i.status <> \'paid\') AS next_due,
                (SELECT i.amount FROM installments i WHERE i.plan_id = p.id AND i.status <> \'paid\' ORDER BY i.due_date, i.seq LIMIT 1) AS next_installment_amount,
                (SELECT i.id FROM installments i WHERE i.plan_id = p.id AND i.status <> \'paid\' ORDER BY i.due_date, i.seq LIMIT 1) AS next_part_id,
                (SELECT MIN(i.due_date) FROM installments i WHERE i.plan_id = p.id) AS first_due
           FROM plans p LEFT JOIN contacts c ON c.id = p.contact_id';

    /** @return array<string,mixed>|null */
    public function find(int $userId, int $id): ?array
    {
        return $this->db->one(self::PLAN_SELECT . ' WHERE p.id = ? AND p.user_id = ?', [$id, $userId]);
    }

    /** Unscoped (services / listeners only). @return array<string,mixed>|null */
    public function raw(int $id): ?array
    {
        return $this->db->one(self::PLAN_SELECT . ' WHERE p.id = ?', [$id]);
    }

    /** Active plans first (nearest due date), cancelled ones excluded. @return list<array<string,mixed>> */
    public function forUser(int $userId): array
    {
        return $this->db->all(
            self::PLAN_SELECT . ' WHERE p.user_id = ? AND p.cancelled_at IS NULL ORDER BY (p.closed_at IS NOT NULL), p.id DESC LIMIT 300',
            [$userId]
        );
    }

    /** Plans an owner shared with $friendId through a linked contact. @return list<array<string,mixed>> */
    public function sharedFor(int $friendId): array
    {
        return $this->db->all(
            self::PLAN_SELECT . ' WHERE (c.linked_user_id = ? OR EXISTS (
                    SELECT 1 FROM organization_members om WHERE om.contact_id = c.id AND om.user_id = ?
                )) AND c.archived_at IS NULL AND p.shared = 1 AND p.cancelled_at IS NULL
              ORDER BY (p.closed_at IS NOT NULL), p.id DESC LIMIT 300',
            [$friendId, $friendId]
        );
    }

    /** @return array<string,mixed>|null a shared plan, only through an active link */
    public function findShared(int $friendId, int $id): ?array
    {
        return $this->db->one(
            self::PLAN_SELECT . ' WHERE p.id = ? AND (c.linked_user_id = ? OR EXISTS (
                    SELECT 1 FROM organization_members om WHERE om.contact_id = c.id AND om.user_id = ?
                )) AND c.archived_at IS NULL AND p.shared = 1 AND p.cancelled_at IS NULL',
            [$id, $friendId, $friendId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function parts(int $planId): array
    {
        return $this->db->all('SELECT * FROM installments WHERE plan_id = ? ORDER BY seq', [$planId]);
    }

    /** @return array<string,mixed>|null */
    public function part(int $id): ?array
    {
        return $this->db->one('SELECT * FROM installments WHERE id = ?', [$id]);
    }

    /** Conditional transitions return false when somebody else got there first (double tap / retry). */
    public function markPaid(int $id, ?int $txId): bool
    {
        return $this->db->exec(
            "UPDATE installments SET status = 'paid', paid_at = ?, tx_id = ? WHERE id = ? AND status <> 'paid'",
            [time(), $txId, $id]
        ) > 0;
    }

    public function claim(int $id, int $by): bool
    {
        return $this->db->exec(
            "UPDATE installments SET status = 'claimed', claimed_by = ?, claimed_at = ? WHERE id = ? AND status = 'pending'",
            [$by, time(), $id]
        ) > 0;
    }

    public function unclaim(int $id): bool
    {
        return $this->db->exec(
            "UPDATE installments SET status = 'pending', claimed_by = NULL, claimed_at = NULL WHERE id = ? AND status = 'claimed'",
            [$id]
        ) > 0;
    }

    public function unpay(int $id): bool
    {
        return $this->db->exec(
            "UPDATE installments SET status = 'pending', paid_at = NULL, tx_id = NULL, claimed_by = NULL, claimed_at = NULL,
                    last_reminded = NULL, reminder_count = 0 WHERE id = ? AND status = 'paid'",
            [$id]
        ) > 0;
    }

    public function setTx(int $id, int $txId): void
    {
        $this->db->exec('UPDATE installments SET tx_id = ? WHERE id = ?', [$txId, $id]);
    }

    public function setClosed(int $planId, ?int $at): void
    {
        $this->db->exec('UPDATE plans SET closed_at = ? WHERE id = ?', [$at, $planId]);
    }

    public function updatePlan(int $userId, int $planId, array $d): void
    {
        $this->db->exec(
            'UPDATE plans SET kind = ?, direction = ?, title = ?, contact_id = ?, account_scope = ?, remind_before = ?,
             shared = ?, in_ledger = ?, ref_no = ?, note = ?
             WHERE id = ? AND user_id = ? AND cancelled_at IS NULL',
            [$d['kind'], $d['direction'], $d['title'], $d['contact_id'], $d['account_scope'], $d['remind_before'],
             (int)$d['shared'], (int)$d['in_ledger'], $d['ref_no'], $d['note'], $planId, $userId]
        );
    }

    public function updateUnpaidDueDates(int $planId, string $firstDue): void
    {
        $parts = $this->parts($planId);
        foreach ($parts as $part) {
            if ($part['status'] === 'paid') {
                continue;
            }
            $due = \App\Support\Jalali::addMonthsIso($firstDue, (int)$part['seq'] - 1);
            $this->db->exec('UPDATE installments SET due_date = ? WHERE id = ?', [$due, $part['id']]);
        }
    }

    public function setScopeForContact(int $userId, int $contactId, string $accountScope): void
    {
        $this->db->exec(
            'UPDATE plans SET account_scope = ? WHERE user_id = ? AND contact_id = ? AND cancelled_at IS NULL',
            [$accountScope, $userId, $contactId]
        );
    }

    public function cancel(int $userId, int $planId): bool
    {
        return $this->db->exec('UPDATE plans SET cancelled_at = ? WHERE id = ? AND user_id = ? AND cancelled_at IS NULL', [time(), $planId, $userId]) > 0;
    }

    public function unpaidCount(int $planId): int
    {
        return (int)$this->db->val("SELECT COUNT(*) FROM installments WHERE plan_id = ? AND status <> 'paid'", [$planId]);
    }

    public function paidCount(int $planId): int
    {
        return (int)$this->db->val("SELECT COUNT(*) FROM installments WHERE plan_id = ? AND status = 'paid'", [$planId]);
    }

    /**
     * Unpaid parts that might need a reminder at $todayIso (exact per-plan lead time is checked by the caller).
     * @return list<array<string,mixed>>
     */
    public function reminderCandidates(string $latestDue, string $todayIso): array
    {
        return $this->db->all(
            "SELECT i.*, p.user_id AS owner_id, p.contact_id, p.kind, p.direction, p.title, p.n_parts, p.remind_before, p.shared,
                    c.name AS contact_name, c.linked_user_id
               FROM installments i
               JOIN plans p ON p.id = i.plan_id
               LEFT JOIN contacts c ON c.id = p.contact_id
              WHERE i.status <> 'paid' AND p.cancelled_at IS NULL AND i.due_date <= ?
                AND (i.last_reminded IS NULL OR i.last_reminded < ?) AND i.reminder_count < 10
              ORDER BY i.due_date, i.id LIMIT 500",
            [$latestDue, $todayIso]
        );
    }

    public function markReminded(int $id, string $todayIso): void
    {
        $this->db->exec('UPDATE installments SET last_reminded = ?, reminder_count = reminder_count + 1 WHERE id = ?', [$todayIso, $id]);
    }

    /** Next unpaid parts across all of a user's plans (dashboard). @return list<array<string,mixed>> */
    public function upcoming(int $userId, int $limit = 10): array
    {
        $limit = max(1, $limit);
        $latestDue = gmdate('Y-m-d', strtotime(Jalali::todayIso() . ' +30 days'));
        return $this->db->all(
            "SELECT i.*, p.kind, p.direction, p.title, p.n_parts, p.contact_id, p.account_scope, c.name AS contact_name
               FROM installments i JOIN plans p ON p.id = i.plan_id LEFT JOIN contacts c ON c.id = p.contact_id
              WHERE p.user_id = ? AND p.cancelled_at IS NULL AND i.status <> 'paid' AND i.due_date <= ?
              ORDER BY i.due_date, i.id LIMIT {$limit}",
            [$userId, $latestDue]
        );
    }

    /** Same, for a linked friend's obligations / receivables. @return list<array<string,mixed>> */
    public function upcomingShared(int $friendId, int $limit = 10): array
    {
        $limit = max(1, $limit);
        $latestDue = gmdate('Y-m-d', strtotime(Jalali::todayIso() . ' +30 days'));
        return $this->db->all(
            "SELECT i.*, p.kind, p.direction, p.title, p.n_parts, p.contact_id, p.account_scope, p.user_id AS owner_id
               FROM installments i JOIN plans p ON p.id = i.plan_id JOIN contacts c ON c.id = p.contact_id
              WHERE (c.linked_user_id = ? OR EXISTS (
                    SELECT 1 FROM organization_members om WHERE om.contact_id = c.id AND om.user_id = ?
                )) AND c.archived_at IS NULL AND p.shared = 1 AND p.cancelled_at IS NULL AND i.status <> 'paid' AND i.due_date <= ?
              ORDER BY i.due_date, i.id LIMIT {$limit}",
            [$friendId, $friendId, $latestDue]
        );
    }

    /** @return list<int> */
    public function sharedUserIds(int $contactId): array
    {
        $rows = $this->db->all(
            'SELECT linked_user_id AS user_id FROM contacts WHERE id = ? AND linked_user_id IS NOT NULL
             UNION
             SELECT user_id FROM organization_members WHERE contact_id = ?',
            [$contactId, $contactId]
        );
        return array_map(static fn($r) => (int)$r['user_id'], $rows);
    }
}

<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\Database;
use App\Core\EventBus;
use App\Repo\ContactRepo;
use App\Repo\PlanRepo;
use App\Repo\TransactionRepo;
use App\Support\Jalali;
use App\Support\Text;
use App\Support\UserError;

/**
 * Installment plans: loans, cheques and debts split into dated parts.
 *
 *  direction 'lent'     = the other side owes me   (I receive the parts)
 *  direction 'borrowed' = I owe the other side     (I pay the parts)
 *
 * A plan may be tied to a person (contact) — then it can be shared with the linked friend and can mirror
 * itself into that person's running account — or stand alone (my own bank loan, my own cheques).
 */
final class PlanService
{
    public const KINDS = ['loan' => 'وام', 'cheque' => 'چک', 'debt' => 'قرض'];
    public const MAX_PARTS = 120;

    public function __construct(
        private Database $db,
        private PlanRepo $plans,
        private ContactRepo $contacts,
        private LedgerService $ledger,
        private TransactionRepo $tx,
        private EventBus $events
    ) {
    }

    /**
     * @param array<string,mixed> $in kind, direction, title, contact_id?, parts?:list<{due,amount}> |
     *        first_due + count + (amount | total), remind_before?, shared?, in_ledger?, ref_no?, note?
     * @return array<string,mixed> the plan row (with parts)
     */
    public function create(int $userId, array $in): array
    {
        $kind = (string)($in['kind'] ?? 'loan');
        if (!isset(self::KINDS[$kind])) {
            throw new UserError('نوع باید وام، چک یا قرض باشد.');
        }
        $direction = (string)($in['direction'] ?? 'lent');
        if (!in_array($direction, ['lent', 'borrowed'], true)) {
            throw new UserError('جهت نامعتبر است.');
        }
        $title = Text::clip(Text::squash((string)($in['title'] ?? '')), 80);
        if ($title === '') {
            $title = self::KINDS[$kind];
        }
        $contactId = !empty($in['contact_id']) ? (int)$in['contact_id'] : null;
        $contact = null;
        if ($contactId !== null) {
            $contact = $this->contacts->find($userId, $contactId) ?? throw new UserError('این شخص پیدا نشد.');
        }
        $accountScope = (string)($in['account_scope'] ?? ($contact['account_scope'] ?? 'personal'));
        if (!in_array($accountScope, ['personal', 'family'], true)) {
            throw new UserError('حوزه حساب نامعتبر است.');
        }
        if ($contact !== null && (string)$contact['account_scope'] !== $accountScope) {
            throw new UserError('حوزه وام یا چک با حوزه حساب طرف حساب یکی نیست.');
        }
        $parts = $this->parts($in);
        $total = array_sum(array_column($parts, 'amount'));
        if ($total > LedgerService::MAX_AMOUNT) {
            throw new UserError('جمع مبلغ بیش از حد مجاز است.');
        }
        $remind = (int)($in['remind_before'] ?? 1);
        if ($remind < 0 || $remind > 30) {
            throw new UserError('یادآوری باید بین ۰ تا ۳۰ روز قبل از سررسید باشد.');
        }
        $refNo = isset($in['ref_no']) ? Text::clip(Text::squash((string)$in['ref_no']), 100) : '';
        $note = isset($in['note']) ? Text::clip(Text::squash((string)$in['note']), 300) : '';

        return $this->db->transaction(function () use ($userId, $kind, $direction, $title, $contact, $contactId, $accountScope, $parts, $total, $remind, $refNo, $note, $in): array {
            $inLedger = $contact !== null && (bool)($in['in_ledger'] ?? true);
            $planId = $this->plans->insertPlan([
                'user_id' => $userId, 'contact_id' => $contactId, 'kind' => $kind, 'direction' => $direction, 'title' => $title,
                'account_scope' => $accountScope, 'total' => $total, 'n_parts' => count($parts), 'remind_before' => $remind,
                'shared' => $contact !== null && (bool)($in['shared'] ?? true), 'in_ledger' => $inLedger,
                'ref_no' => $refNo !== '' ? $refNo : null, 'note' => $note !== '' ? $note : null,
            ]);
            foreach ($parts as $i => $p) {
                $this->plans->insertPart($planId, $i + 1, $p['due'], $p['amount']);
            }
            if ($inLedger) {
                $this->ledger->record(
                    $userId, (int)$contactId, $direction === 'lent' ? 'add' : 'sub', $total,
                    self::KINDS[$kind] . ': ' . $title . ' (' . count($parts) . ' قسط)', 'plan', null, $userId, 'plan', $planId
                );
            }
            $this->events->emit('plan.created', ['plan_id' => $planId, 'user_id' => $userId]);
            return $this->detail($userId, $planId);
        });
    }

    /** @return list<array{due:string,amount:int}> */
    private function parts(array $in): array
    {
        $out = [];
        if (!empty($in['parts']) && is_array($in['parts'])) {
            foreach ($in['parts'] as $p) {
                $due = Jalali::parseDate((string)($p['due'] ?? '')) ?? throw new UserError('تاریخ سررسید نامعتبر است (مثل ۱۴۰۵/۰۹/۱۰).');
                $out[] = ['due' => $due, 'amount' => $this->amount($p['amount'] ?? 0)];
            }
        } else {
            $n = (int)($in['count'] ?? 1);
            $first = Jalali::parseDate((string)($in['first_due'] ?? '')) ?? throw new UserError('تاریخ اولین سررسید نامعتبر است (مثل ۱۴۰۵/۰۹/۱۰).');
            if ($n < 1) {
                throw new UserError('تعداد قسط باید حداقل ۱ باشد.');
            }
            if ($n > self::MAX_PARTS) {
                throw new UserError('حداکثر ' . self::MAX_PARTS . ' قسط مجاز است.');
            }
            if (!empty($in['amount'])) {
                $each = $this->amount($in['amount']);
                $amounts = array_fill(0, $n, $each);
            } else {
                $total = $this->amount($in['total'] ?? 0);
                if ($total < $n) {
                    throw new UserError('مبلغ کل کمتر از تعداد قسط‌هاست.');
                }
                $base = intdiv($total, $n);
                $amounts = array_fill(0, $n, $base);
                $amounts[$n - 1] += $total - $base * $n;  // the remainder goes to the last part
            }
            for ($i = 0; $i < $n; $i++) {
                $out[] = ['due' => Jalali::addMonthsIso($first, $i), 'amount' => $amounts[$i]];
            }
        }
        if ($out === []) {
            throw new UserError('حداقل یک قسط لازم است.');
        }
        if (count($out) > self::MAX_PARTS) {
            throw new UserError('حداکثر ' . self::MAX_PARTS . ' قسط مجاز است.');
        }
        usort($out, static fn($a, $b) => strcmp($a['due'], $b['due']));
        return $out;
    }

    private function amount(mixed $v): int
    {
        $n = is_numeric($v) ? (int)$v : 0;
        if ($n <= 0 || $n > LedgerService::MAX_AMOUNT) {
            throw new UserError('مبلغ نامعتبر است.');
        }
        return $n;
    }

    /** @return array<string,mixed> plan + 'parts' */
    public function detail(int $userId, int $planId): array
    {
        $p = $this->plans->find($userId, $planId) ?? throw new UserError('این مورد پیدا نشد.');
        return $p + ['parts' => $this->plans->parts($planId)];
    }

    /** Owner marks a part as paid (received for 'lent', paid for 'borrowed'); also used to approve a friend's claim. @return array<string,mixed> */
    public function markPaid(int $ownerId, int $partId): array
    {
        return $this->db->transaction(function () use ($ownerId, $partId): array {
            $part = $this->plans->part($partId) ?? throw new UserError('این قسط پیدا نشد.');
            $plan = $this->plans->find($ownerId, (int)$part['plan_id']) ?? throw new UserError('این قسط پیدا نشد.');
            if ($plan['cancelled_at'] !== null) {
                throw new UserError('این مورد لغو شده است.');
            }
            if ($part['status'] === 'paid') {
                throw new UserError('این قسط قبلاً پرداخت‌شده ثبت شده.');
            }
            $txId = null;
            if ($plan['in_ledger'] && $plan['contact_id'] !== null) {
                $r = $this->ledger->record(
                    $ownerId, (int)$plan['contact_id'], $plan['direction'] === 'lent' ? 'sub' : 'add', (int)$part['amount'],
                    'قسط ' . $part['seq'] . '/' . $plan['n_parts'] . ' — ' . $plan['title'], 'plan', null, $ownerId, 'installment', $partId
                );
                $txId = $r['id'];
            }
            if (!$this->plans->markPaid($partId, $txId)) {
                throw new UserError('این قسط قبلاً پرداخت‌شده ثبت شده.');
            }
            $closed = $this->plans->unpaidCount((int)$plan['id']) === 0;
            if ($closed) {
                $this->plans->setClosed((int)$plan['id'], time());
            }
            $this->events->emit('installment.paid', [
                'part_id' => $partId, 'plan_id' => (int)$plan['id'], 'owner_id' => $ownerId, 'by_claim' => $part['status'] === 'claimed', 'closed' => $closed,
            ]);
            return ['part' => $this->plans->part($partId), 'plan' => $this->detail($ownerId, (int)$plan['id']), 'closed' => $closed];
        });
    }

    /** Linked friend says "I paid this part" — recorded only after the owner approves. @return array<string,mixed> */
    public function claim(int $friendId, int $partId): array
    {
        return $this->db->transaction(function () use ($friendId, $partId): array {
            $part = $this->plans->part($partId) ?? throw new UserError('این قسط پیدا نشد.');
            $plan = $this->plans->findShared($friendId, (int)$part['plan_id']) ?? throw new UserError('این قسط پیدا نشد.');
            if ($plan['direction'] !== 'lent') {
                throw new UserError('این قسط را طرف مقابل باید پرداخت کند، نه تو.');
            }
            if ($part['status'] === 'paid') {
                throw new UserError('این قسط قبلاً پرداخت‌شده ثبت شده.');
            }
            if ($part['status'] === 'claimed') {
                throw new UserError('منتظر تایید صاحب حساب هستی.');
            }
            if (!$this->plans->claim($partId, $friendId)) {
                throw new UserError('منتظر تایید صاحب حساب هستی.');
            }
            $this->events->emit('installment.claimed', [
                'part_id' => $partId, 'plan_id' => (int)$plan['id'], 'owner_id' => (int)$plan['user_id'], 'friend_id' => $friendId,
            ]);
            return $this->plans->part($partId) ?? [];
        });
    }

    public function rejectClaim(int $ownerId, int $partId): void
    {
        $part = $this->plans->part($partId) ?? throw new UserError('این قسط پیدا نشد.');
        $plan = $this->plans->find($ownerId, (int)$part['plan_id']) ?? throw new UserError('این قسط پیدا نشد.');
        if (!$this->plans->unclaim($partId)) {
            throw new UserError('اعلامی برای رد کردن نیست.');
        }
        $this->events->emit('installment.rejected', [
            'part_id' => $partId, 'plan_id' => (int)$plan['id'], 'owner_id' => $ownerId, 'friend_id' => (int)($part['claimed_by'] ?? 0),
        ]);
    }

    /** Revert a part to unpaid (and void its ledger row). */
    public function undoPaid(int $ownerId, int $partId): void
    {
        $this->db->transaction(function () use ($ownerId, $partId): void {
            $part = $this->plans->part($partId) ?? throw new UserError('این قسط پیدا نشد.');
            $plan = $this->plans->find($ownerId, (int)$part['plan_id']) ?? throw new UserError('این قسط پیدا نشد.');
            if ($part['status'] !== 'paid') {
                throw new UserError('این قسط پرداخت‌شده نیست.');
            }
            if ($part['tx_id'] !== null) {
                $this->ledger->void($ownerId, (int)$part['tx_id']);   // refuses when the row belongs to a closed settlement
            }
            $this->plans->unpay($partId);
            $this->plans->setClosed((int)$plan['id'], null);
        });
    }

    /** Remove a plan that has no payments yet (its ledger row is voided). */
    public function cancel(int $ownerId, int $planId): void
    {
        $this->db->transaction(function () use ($ownerId, $planId): void {
            $plan = $this->plans->find($ownerId, $planId) ?? throw new UserError('این مورد پیدا نشد.');
            if ($this->plans->paidCount($planId) > 0) {
                throw new UserError('برای این مورد پرداخت ثبت شده؛ اول پرداخت‌ها را برگردان.');
            }
            if ($plan['in_ledger']) {
                $row = $this->tx->findByRef($ownerId, 'plan', $planId);
                if ($row !== null) {
                    $this->ledger->void($ownerId, (int)$row['id']);
                }
            }
            $this->plans->cancel($ownerId, $planId);
        });
    }

    /** Update plan metadata and unpaid scheduling. Amount and installment count never change. */
    public function update(int $ownerId, int $planId, array $in): array
    {
        return $this->db->transaction(function () use ($ownerId, $planId, $in): array {
            $plan = $this->plans->find($ownerId, $planId) ?? throw new UserError('این مورد پیدا نشد.');
            if ($plan['cancelled_at'] !== null) {
                throw new UserError('این مورد لغو شده است.');
            }

            $kind = (string)($in['kind'] ?? $plan['kind']);
            if (!isset(self::KINDS[$kind])) {
                throw new UserError('نوع باید وام، چک یا قرض باشد.');
            }
            $direction = (string)($in['direction'] ?? $plan['direction']);
            if (!in_array($direction, ['lent', 'borrowed'], true)) {
                throw new UserError('جهت نامعتبر است.');
            }
            $title = Text::clip(Text::squash((string)($in['title'] ?? $plan['title'])), 80);
            if ($title === '') {
                $title = self::KINDS[$kind];
            }
            $contactId = !empty($in['contact_id']) ? (int)$in['contact_id'] : null;
            $contact = null;
            if ($contactId !== null) {
                $contact = $this->contacts->find($ownerId, $contactId) ?? throw new UserError('این شخص پیدا نشد.');
            }
            $accountScope = (string)($in['account_scope'] ?? $plan['account_scope']);
            if (!in_array($accountScope, ['personal', 'family'], true)) {
                throw new UserError('حوزه حساب نامعتبر است.');
            }
            if ($contact !== null && (string)$contact['account_scope'] !== $accountScope
                && $contactId !== (int)($plan['contact_id'] ?? 0)) {
                throw new UserError('برای تغییر حوزه، ابتدا حوزه حساب طرف‌حساب را از کارت خودش تغییر بده.');
            }
            $remind = (int)($in['remind_before'] ?? $plan['remind_before']);
            if ($remind < 0 || $remind > 30) {
                throw new UserError('یادآوری باید بین ۰ تا ۳۰ روز قبل از سررسید باشد.');
            }
            $refNo = Text::clip(Text::squash((string)($in['ref_no'] ?? '')), 100);
            $note = Text::clip(Text::squash((string)($in['note'] ?? '')), 300);
            $firstDueInput = trim((string)($in['first_due'] ?? ''));
            $firstDue = $firstDueInput !== '' ? (Jalali::parseDate($firstDueInput) ?? throw new UserError('تاریخ اولین سررسید نامعتبر است.')) : null;
            $shared = (bool)($in['shared'] ?? true);
            $inLedger = $contact !== null && (bool)($in['in_ledger'] ?? true);

            $ledgerFieldsChanged = $direction !== (string)$plan['direction']
                || $contactId !== ($plan['contact_id'] !== null ? (int)$plan['contact_id'] : null)
                || $inLedger !== ((bool)$plan['in_ledger']);
            if ($ledgerFieldsChanged && $this->plans->paidCount($planId) > 0) {
                throw new UserError('جهت، طرف حساب و ثبت در حساب بعد از شروع پرداخت قابل تغییر نیست.');
            }
            if ($firstDue !== null && $firstDue !== (string)$plan['first_due'] && $this->plans->paidCount($planId) > 0) {
                throw new UserError('تاریخ اقساط بعد از ثبت پرداخت قابل تغییر نیست.');
            }

            if ($ledgerFieldsChanged) {
                $oldRow = $this->tx->findByRef($ownerId, 'plan', $planId);
                if ($oldRow !== null) {
                    $this->ledger->void($ownerId, (int)$oldRow['id']);
                }
                if ($inLedger && $contactId !== null) {
                    $this->ledger->record(
                        $ownerId, $contactId, $direction === 'lent' ? 'add' : 'sub', (int)$plan['total'],
                        self::KINDS[$kind] . ': ' . $title . ' (' . (int)$plan['n_parts'] . ' قسط)',
                        'plan', null, $ownerId, 'plan', $planId
                    );
                }
            }

            if ($contact !== null && (string)$contact['account_scope'] !== $accountScope) {
                $this->contacts->setAccountScope($ownerId, $contactId, $accountScope);
                $this->plans->setScopeForContact($ownerId, $contactId, $accountScope);
            }

            $this->plans->updatePlan($ownerId, $planId, [
                'kind' => $kind,
                'direction' => $direction,
                'title' => $title,
                'contact_id' => $contactId,
                'account_scope' => $accountScope,
                'remind_before' => $remind,
                'shared' => $shared,
                'in_ledger' => $inLedger,
                'ref_no' => $refNo !== '' ? $refNo : null,
                'note' => $note !== '' ? $note : null,
            ]);
            if ($firstDue !== null && $firstDue !== (string)$plan['first_due']) {
                $this->plans->updateUnpaidDueDates($planId, $firstDue);
            }
            return $this->detail($ownerId, $planId);
        });
    }

    // ---- reads --------------------------------------------------------------------------------

    /** @return list<array<string,mixed>> */
    public function listFor(int $userId): array
    {
        return $this->plans->forUser($userId);
    }

    /** @return list<array<string,mixed>> */
    public function sharedWith(int $friendId): array
    {
        return $this->plans->sharedFor($friendId);
    }

    /** @return array<string,mixed> plan + parts for a linked friend */
    public function sharedDetail(int $friendId, int $planId): array
    {
        $p = $this->plans->findShared($friendId, $planId) ?? throw new UserError('این مورد پیدا نشد.');
        return $p + ['parts' => $this->plans->parts($planId)];
    }

    /** @return list<array<string,mixed>> */
    public function upcoming(int $userId, int $limit = 10): array
    {
        return $this->plans->upcoming($userId, $limit);
    }
}

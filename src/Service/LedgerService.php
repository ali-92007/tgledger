<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\EventBus;
use App\Repo\ContactRepo;
use App\Repo\TransactionRepo;
use App\Support\Text;
use App\Support\UserError;

/**
 * The single place where money moves. Handlers, the future mini-app API and the invoice module
 * all go through here so rules (ownership, limits, events) stay in one spot.
 */
final class LedgerService
{
    public const MAX_AMOUNT = 10_000_000_000_000;

    public function __construct(
        private ContactRepo $contacts,
        private TransactionRepo $tx,
        private EventBus $events
    ) {
    }

    /**
     * @param 'add'|'sub' $type add = contact owes more · sub = contact owes less
     * @return array{id:int, contact:array<string,mixed>, balance:int, amount:int, type:string, reason:?string}
     */
    public function record(
        int $userId,
        int $contactId,
        string $type,
        int $amount,
        ?string $reason = null,
        string $source = 'manual',
        ?int $claimId = null,
        ?int $createdBy = null,
        ?string $refType = null,
        ?int $refId = null,
        ?string $invoiceNote = null
    ): array {
        if (!in_array($type, ['add', 'sub'], true)) {
            throw new \InvalidArgumentException('type');
        }
        if ($amount <= 0 || $amount > self::MAX_AMOUNT) {
            throw new UserError('مبلغ نامعتبر است.');
        }
        $contact = $this->contacts->find($userId, $contactId) ?? throw new UserError('این شخص پیدا نشد.');
        $reason = $reason === null ? null : Text::clip(Text::squash($reason), 300);
        if ($reason === '') {
            $reason = null;
        }
        if ($invoiceNote !== null) {
            if ($contact['contact_type'] !== 'organization') {
                throw new UserError('توضیحات فاکتور فقط برای سازمان‌ها قابل استفاده است.');
            }
            $invoiceNote = trim(str_replace(["\r\n", "\r"], "\n", $invoiceNote));
            if (mb_strlen($invoiceNote) > 1000) {
                throw new UserError('توضیحات فاکتور حداکثر ۱۰۰۰ نویسه باشد.');
            }
            if ($invoiceNote === '') {
                $invoiceNote = null;
            }
        }

        $id = $this->tx->insert([
            'user_id' => $userId, 'contact_id' => $contactId, 'type' => $type,
            'delta' => $type === 'add' ? $amount : -$amount, 'reason' => $reason, 'source' => $source,
            'claim_id' => $claimId, 'ref_type' => $refType, 'ref_id' => $refId, 'created_by' => $createdBy ?? $userId,
        ]);
        $balance = $this->tx->balance($contactId);

        $this->events->emit('tx.recorded', [
            'tx_id' => $id, 'user_id' => $userId, 'contact_id' => $contactId, 'type' => $type,
            'amount' => $amount, 'reason' => $reason, 'source' => $source, 'balance' => $balance, 'created_at' => time(),
            'invoice_note' => $invoiceNote,
        ]);
        return ['id' => $id, 'contact' => $contact, 'balance' => $balance, 'amount' => $amount, 'type' => $type, 'reason' => $reason];
    }

    /** Soft-cancel a transaction. Null when missing / not yours / already voided. @return array<string,mixed>|null */
    public function void(int $userId, int $txId): ?array
    {
        $row = $this->tx->findOwned($userId, $txId);
        if ($row === null || $row['voided_at'] !== null) {
            return null;
        }
        if ($row['settlement_id'] !== null) {
            throw new UserError('این تراکنش جزو یک تسویه‌ی بسته‌شده است و قابل لغو نیست.');
        }
        if (!$this->tx->void($txId)) {
            return null;
        }
        $balance = $this->tx->balance((int)$row['contact_id']);
        $this->events->emit('tx.voided', [
            'tx_id' => $txId, 'user_id' => $userId, 'contact_id' => (int)$row['contact_id'],
            'delta' => (int)$row['delta'], 'reason' => $row['reason'], 'balance' => $balance,
        ]);
        return $row + ['balance' => $balance];
    }

    public function balance(int $contactId): int
    {
        return $this->tx->balance($contactId);
    }

    /** @return array{rows:list<array<string,mixed>>, page:int, pages:int, total:int} */
    public function statementPage(int $userId, ?int $contactId, int $page, int $perPage = 8, int|string|null $scope = null, ?string $accountScope = null): array
    {
        $total = $this->tx->count($userId, $contactId, $scope, $accountScope);
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        return [
            'rows' => $this->tx->page($userId, $contactId, $perPage, ($page - 1) * $perPage, $scope, $accountScope),
            'page' => $page, 'pages' => $pages, 'total' => $total,
        ];
    }

    /** @return array{rows:list<array<string,mixed>>, page:int, pages:int, total:int} */
    public function sharedStatementPage(int $friendId, int $contactId, int $page, int $perPage = 8): array
    {
        $total = $this->tx->countShared($friendId, $contactId);
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        return [
            'rows' => $this->tx->pageShared($friendId, $contactId, $perPage, ($page - 1) * $perPage),
            'page' => $page, 'pages' => $pages, 'total' => $total,
        ];
    }

    /** @return array{people:list<array<string,mixed>>, receivable:int, payable:int, net:int} */
    public function summary(int $userId, ?string $accountScope = 'personal'): array
    {
        $people = $this->contacts->listWithBalance($userId, $accountScope);
        $recv = $pay = 0;
        foreach ($people as $p) {
            $b = (int)$p['balance'];
            $b > 0 ? $recv += $b : $pay += -$b;
        }
        return ['people' => $people, 'receivable' => $recv, 'payable' => $pay, 'net' => $recv - $pay];
    }

    /** @return array<string,mixed>|null */
    public function lastActive(int $userId): ?array
    {
        return $this->tx->lastActive($userId);
    }
}

<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\Database;
use App\Core\EventBus;
use App\Repo\ContactRepo;
use App\Repo\SettlementRepo;
use App\Repo\TransactionRepo;
use App\Support\Text;
use App\Support\UserError;

/**
 * "تسویه": when the account with a person is back to zero, close the current period under a title
 * (e.g. «تسویه آذر ۱۴۰۵»). The rows stay in the database and in the archive; the live statement and
 * the Excel export only show the new (open) period, and old periods can be picked by title.
 */
final class SettlementService
{
    public function __construct(
        private Database $db,
        private ContactRepo $contacts,
        private TransactionRepo $tx,
        private SettlementRepo $settlements,
        private EventBus $events
    ) {
    }

    /** @return array<string,mixed> the new settlement row */
    public function settle(int $userId, int $contactId, string $title): array
    {
        $title = Text::clip(Text::squash($title), 80);
        if ($title === '') {
            throw new UserError('یک عنوان برای تسویه بنویس؛ مثلاً «تسویه آذر».');
        }
        return $this->db->transaction(function () use ($userId, $contactId, $title): array {
            $contact = $this->contacts->find($userId, $contactId) ?? throw new UserError('این شخص پیدا نشد.');
            $t = $this->tx->openTotals($contactId);
            if ($t['n'] === 0) {
                throw new UserError('از تسویه‌ی قبلی تراکنش جدیدی ثبت نشده؛ چیزی برای تسویه نیست.');
            }
            $open = $t['add'] - $t['sub'];
            if ($open !== 0) {
                throw new UserError('تسویه فقط وقتی ممکن است که مانده‌ی حساب صفر باشد. مانده‌ی فعلی: ' . \App\Support\Money::format($open) . ' تومان');
            }
            $id = $this->settlements->insert([
                'user_id' => $userId, 'contact_id' => $contactId, 'title' => $title, 'tx_count' => $t['n'],
                'total_add' => $t['add'], 'total_sub' => $t['sub'], 'first_at' => $t['first'], 'last_at' => $t['last'],
            ]);
            $this->tx->assignOpenToSettlement($contactId, $id);
            $this->events->emit('settlement.created', [
                'settlement_id' => $id, 'user_id' => $userId, 'contact_id' => $contactId, 'title' => $title, 'tx_count' => $t['n'],
            ]);
            return ($this->settlements->find($userId, $id) ?? []) + ['contact_name' => $contact['name']];
        });
    }

    /** Can this person's account be settled right now? @return array{ok:bool,open_count:int,balance:int,reason:?string} */
    public function status(int $userId, int $contactId): array
    {
        $t = $this->tx->openTotals($contactId);
        $bal = $t['add'] - $t['sub'];
        $reason = match (true) {
            $t['n'] === 0 => 'تراکنش جدیدی برای تسویه نیست',
            $bal !== 0 => 'مانده باید صفر باشد',
            default => null,
        };
        return ['ok' => $reason === null, 'open_count' => $t['n'], 'balance' => $bal, 'reason' => $reason];
    }

    /** @return list<array<string,mixed>> */
    public function list(int $userId, int $contactId): array
    {
        return $this->settlements->forContact($userId, $contactId);
    }

    /** @return array<string,mixed>|null */
    public function find(int $userId, int $id): ?array
    {
        return $this->settlements->find($userId, $id);
    }
}

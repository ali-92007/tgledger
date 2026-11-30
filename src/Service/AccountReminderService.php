<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\Database;
use App\Repo\ContactRepo;
use App\Repo\UserRepo;
use App\Support\Money;
use App\Support\Text;
use App\Support\UserError;

final class AccountReminderService
{
    private const COOLDOWN = 86_400;

    public function __construct(
        private Database $db,
        private ContactRepo $contacts,
        private LedgerService $ledger,
        private UserRepo $users,
        private Notifier $notifier
    ) {
    }

    /** @return array{sent_count:int,recipient_count:int,next_allowed_at:int} */
    public function send(int $ownerId, int $contactId): array
    {
        $contact = $this->contacts->find($ownerId, $contactId);
        if ($contact === null) {
            throw new UserError('این حساب پیدا نشد.');
        }
        $balance = $this->ledger->balance($contactId);
        if ($balance <= 0) {
            throw new UserError('برای این حساب ماندهٔ بدهی قابل یادآوری وجود ندارد.');
        }
        $recipients = $this->contacts->shareRecipients($contactId);
        if ($recipients === []) {
            throw new UserError('اول یک نفر را به این حساب دعوت کن.');
        }

        $now = time();
        $this->db->transaction(function () use ($ownerId, $contactId, $now): void {
            $this->db->exec(
                'INSERT OR IGNORE INTO account_reminders (contact_id, sent_by, sent_at) VALUES (?, ?, 0)',
                [$contactId, $ownerId]
            );
            $updated = $this->db->exec(
                'UPDATE account_reminders SET sent_by = ?, sent_at = ?
                  WHERE contact_id = ? AND sent_at <= ?',
                [$ownerId, $now, $contactId, $now - self::COOLDOWN]
            );
            if ($updated === 0) {
                $sentAt = $this->db->val('SELECT sent_at FROM account_reminders WHERE contact_id = ?', [$contactId]);
                $remaining = self::COOLDOWN - ($now - (int)$sentAt);
                $hours = max(1, (int)ceil($remaining / 3600));
                throw new UserError("یادآوری قبلاً ارسال شده؛ حدود {$hours} ساعت دیگر دوباره می‌توانی بفرستی.");
            }
        });

        $ownerName = Text::e(UserRepo::displayName($this->users->find($ownerId)));
        $accountName = Text::e((string)$contact['name']);
        $message = "🔔 <b>یادآوری دوستانه</b>\n"
            . "<b>{$ownerName}</b> یادآوری می‌کند که ماندهٔ حساب «<b>{$accountName}</b>» "
            . '<b>' . Money::format($balance) . " تومان</b> است.\n"
            . 'اگر پرداختی انجام دادی، از طریق ربات با صاحب حساب هماهنگ کن.';
        $sentCount = 0;
        foreach ($recipients as $recipientId) {
            if ($this->notifier->send($recipientId, $message)) {
                $sentCount++;
            }
        }

        return [
            'sent_count' => $sentCount,
            'recipient_count' => count($recipients),
            'next_allowed_at' => $now + self::COOLDOWN,
        ];
    }
}

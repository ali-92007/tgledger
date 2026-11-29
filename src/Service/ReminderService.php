<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\Config;
use App\Repo\PlanRepo;
use App\Support\Jalali;
use App\Support\Money;
use App\Support\PlanView;
use App\Support\Text;
use App\Telegram\Kb;

/**
 * Sends the installment reminders ("قسط X امروز سررسید می‌شود") to the owner and, for shared plans the
 * other side has to pay, to the linked friend — with glass buttons to act right from the message.
 * Run from cron:  php bin/remind.php   (hourly is fine; each part is reminded at most once per day,
 * starting `remind_before` days before the due date and repeating daily while overdue, up to 10 times).
 */
final class ReminderService
{
    public function __construct(private PlanRepo $plans, private Notifier $notifier, private \App\Repo\UserRepo $users, private Config $config)
    {
    }

    /** @return array{sent:int, parts:int} */
    public function run(?int $now = null, bool $force = false): array
    {
        $now ??= time();
        $hour = (int)(new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('Asia/Tehran'))->format('G');
        if (!$force && $hour < (int)$this->config->get('REMIND_HOUR', '9')) {
            return ['sent' => 0, 'parts' => 0];
        }
        $today = Jalali::todayIso($now);
        $horizon = date('Y-m-d', strtotime($today . ' +30 days UTC'));
        $sent = $parts = 0;
        foreach ($this->plans->reminderCandidates($horizon, $today) as $r) {
            if (PlanView::daysUntil((string)$r['due_date'], $today) > (int)$r['remind_before']) {
                continue;
            }
            $this->plans->markReminded((int)$r['id'], $today);   // first: a crash must never cause a reminder storm
            $parts++;
            $sent += $this->remind($r, $today);
        }
        return ['sent' => $sent, 'parts' => $parts];
    }

    /** @param array<string,mixed> $r */
    private function remind(array $r, string $today): int
    {
        $n = 0;
        $id = (int)$r['id'];
        $lent = $r['direction'] === 'lent';
        $who = $r['contact_name'] !== null ? ' · ' . Text::e((string)$r['contact_name']) : '';
        $base = PlanView::partTitle($r) . $who . "\n💰 " . Money::format((int)$r['amount']) . " تومان\n📅 سررسید: " . PlanView::due((string)$r['due_date'], $today);

        // owner
        if ($r['status'] === 'claimed') {
            $n += (int)$this->notifier->send((int)$r['owner_id'], "🔔 <b>پرداخت اعلام شد</b>\n" . $base . "\nطرف مقابل می‌گوید پرداخت کرده؛ تایید می‌کنی؟",
                Kb::inline([[Kb::btn('✅ تایید', 'i:ok:' . $id), Kb::btn('✖️ رد', 'i:no:' . $id)]]));
        } else {
            $n += (int)$this->notifier->send(
                (int)$r['owner_id'],
                ($lent ? "🔔 <b>سررسید قسط (دریافتی)</b>\n" : "🔔 <b>سررسید قسط (پرداختی)</b>\n") . $base,
                Kb::inline([[Kb::btn($lent ? '✅ دریافت شد' : '✅ پرداخت کردم', 'i:paid:' . $id)], [Kb::btn('📅 اقساط من', 'i:list')]])
            );
        }

        // linked friend owes this part → remind him too
        if ($lent && $r['shared'] && $r['contact_id'] !== null && $r['status'] === 'pending') {
            $owner = \App\Repo\UserRepo::displayName($this->users->find((int)$r['owner_id']));
            $message = "🔔 <b>یادآوری قسط</b>\n" . PlanView::partTitle($r) . ' برای <b>' . Text::e($owner) . "</b>\n💰 " . Money::format((int)$r['amount'])
                . " تومان\n📅 سررسید: " . PlanView::due((string)$r['due_date'], $today) . "\nبعد از پرداخت، دکمه‌ی زیر را بزن تا برای تایید به او اطلاع بدهم.";
            foreach ($this->plans->sharedUserIds((int)$r['contact_id']) as $friendId) {
                $n += (int)$this->notifier->send(
                    $friendId,
                    $message,
                    Kb::inline([[Kb::btn('✅ پرداخت کردم', 'i:claim:' . $id)]])
                );
            }
        }
        return $n;
    }
}

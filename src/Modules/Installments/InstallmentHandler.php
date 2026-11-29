<?php
declare(strict_types=1);

namespace App\Modules\Installments;

use App\Core\Container;
use App\Core\EventBus;
use App\Core\Router;
use App\Modules\Core\Menu;
use App\Repo\PlanRepo;
use App\Repo\UserRepo;
use App\Service\LedgerService;
use App\Service\Notifier;
use App\Service\PlanService;
use App\Support\Fa;
use App\Support\Money;
use App\Support\PlanView;
use App\Support\Text;
use App\Support\UserError;
use App\Support\View;
use App\Telegram\Ctx;
use App\Telegram\Kb;

/** Bot side of installments: list, "paid" / "I paid" buttons, approvals and the DMs around them. Creation lives in the mini app. */
final class InstallmentHandler
{
    public function __construct(private Container $di)
    {
    }

    private function plans(): PlanService { return $this->di->get(PlanService::class); }
    private function repo(): PlanRepo { return $this->di->get(PlanRepo::class); }
    private function notifier(): Notifier { return $this->di->get(Notifier::class); }
    private function users(): UserRepo { return $this->di->get(UserRepo::class); }

    public function register(Router $r): void
    {
        $r->command(['installments', 'aghsat', 'plans'], [$this, 'list']);
        $r->callback('i:list', [$this, 'list']);
        $r->callback('i:paid', fn(Ctx $c, array $a) => $this->paid($c, (int)($a[0] ?? 0)));
        $r->callback('i:ok', fn(Ctx $c, array $a) => $this->paid($c, (int)($a[0] ?? 0)));
        $r->callback('i:no', [$this, 'reject']);
        $r->callback('i:claim', [$this, 'claim']);

        $bus = $this->di->get(EventBus::class);
        $bus->on('installment.claimed', [$this, 'onClaimed']);
        $bus->on('installment.rejected', [$this, 'onRejected']);
        $bus->on('installment.paid', [$this, 'onPaid']);
        $bus->on('plan.created', [$this, 'onPlanCreated']);
    }

    // ---- views -------------------------------------------------------------------------------

    private function line(array $p, ?string $today = null): string
    {
        $who = $p['contact_name'] ?? null;
        return '📅 ' . PlanView::due((string)$p['due_date'], $today) . "\n    " . PlanView::partTitle($p)
            . ($who ? ' · ' . Text::e((string)$who) : '') . ' · <b>' . Money::format((int)$p['amount']) . '</b>'
            . match ($p['status']) { 'claimed' => ' · ⏳ منتظر تایید', default => '' };
    }

    public function list(Ctx $c, array $a = []): void
    {
        $c->answer();
        $mine = $this->repo()->upcoming($c->userId, 8);
        $theirs = $this->repo()->upcomingShared($c->userId, 8);
        $today = \App\Support\Jalali::todayIso();
        $t = "📅 <b>اقساط من</b>\n";
        $rows = [];
        if ($mine === [] && $theirs === []) {
            $t .= "\nهنوز قسطی ثبت نشده. وام، چک یا قرض را از مینی‌اپ تعریف کن.";
        }
        if ($mine !== []) {
            $t .= "\n<b>حساب خودم</b>\n" . implode("\n", array_map(fn($p) => $this->line($p, $today), $mine)) . "\n";
            foreach (array_slice($mine, 0, 6) as $p) {
                $rows[] = [Kb::btn(($p['direction'] === 'lent' ? '✅ دریافت شد: ' : '✅ پرداخت کردم: ') . Fa::digits((string)$p['seq']) . ' ' . Text::clip((string)$p['title'], 16), 'i:paid:' . $p['id'])];
            }
        }
        if ($theirs !== []) {
            $t .= "\n<b>اقساطی که دیگران برایم ثبت کرده‌اند</b>\n";
            foreach ($theirs as $p) {
                $owner = UserRepo::displayName($this->users()->find((int)$p['owner_id']));
                $t .= $this->line($p, $today) . ' · ' . Text::e($owner) . "\n";
                if ($p['direction'] === 'lent' && $p['status'] === 'pending') {
                    $rows[] = [Kb::btn('✅ پرداخت کردم: ' . Fa::digits((string)$p['seq']) . ' ' . Text::clip((string)$p['title'], 16), 'i:claim:' . $p['id'])];
                }
            }
        }
        $app = $this->di->get(Menu::class)->appButton($c->isPrivate);
        $rows[] = array_values(array_filter([$app, Kb::btn('🏠 منو', 'm:home')]));
        $c->edit($t, Kb::inline($rows));
    }

    // ---- actions -----------------------------------------------------------------------------

    private function paid(Ctx $c, int $partId): void
    {
        try {
            $r = $this->plans()->markPaid($c->userId, $partId);
        } catch (UserError $e) {
            $c->answer($e->getMessage(), true);
            return;
        }
        $c->answer('ثبت شد ✅');
        $plan = $r['plan'];
        $t = '✅ قسط ' . Fa::digits((string)$r['part']['seq']) . ' از ' . Fa::digits((string)$plan['n_parts']) . ' — ' . Text::e((string)$plan['title']) . ' ثبت شد.';
        if ($plan['contact_id'] !== null && $plan['in_ledger']) {
            $t .= "\n" . View::ownerBalance((string)$plan['contact_name'], $this->di->get(LedgerService::class)->balance((int)$plan['contact_id']));
        }
        if ($r['closed']) {
            $t .= "\n🎉 همه‌ی اقساط این مورد پرداخت شد.";
        }
        $c->edit($t, Kb::inline([[Kb::btn('📅 اقساط من', 'i:list'), Kb::btn('🏠 منو', 'm:home')]]));
    }

    public function claim(Ctx $c, array $a): void
    {
        try {
            $this->plans()->claim($c->userId, (int)($a[0] ?? 0));
        } catch (UserError $e) {
            $c->answer($e->getMessage(), true);
            return;
        }
        $c->answer('برای تایید فرستاده شد');
        $c->edit("✅ اعلام پرداخت شد؛ بعد از تایید صاحب حساب ثبت می‌شود.", Kb::inline([[Kb::btn('📅 اقساط من', 'i:list')]]));
    }

    public function reject(Ctx $c, array $a): void
    {
        try {
            $this->plans()->rejectClaim($c->userId, (int)($a[0] ?? 0));
        } catch (UserError $e) {
            $c->answer($e->getMessage(), true);
            return;
        }
        $c->answer('رد شد');
        $c->edit('✖️ اعلام پرداخت رد شد و قسط دوباره «منتظر پرداخت» است.', Kb::inline([[Kb::btn('📅 اقساط من', 'i:list')]]));
    }

    // ---- DMs ---------------------------------------------------------------------------------

    /** @param array<string,mixed> $e */
    public function onClaimed(array $e): void
    {
        $part = $this->repo()->part((int)$e['part_id']);
        $plan = $this->repo()->raw((int)$e['plan_id']);
        if ($part === null || $plan === null) {
            return;
        }
        $friend = UserRepo::displayName($this->users()->find((int)$e['friend_id']));
        $this->notifier()->send(
            (int)$e['owner_id'],
            '🔔 <b>' . Text::e($friend) . '</b> اعلام کرد این قسط را پرداخت کرده:' . "\n" . PlanView::partTitle($plan + ['seq' => $part['seq']])
            . "\n💰 " . Money::format((int)$part['amount']) . ' تومان — تایید می‌کنی؟',
            Kb::inline([[Kb::btn('✅ تایید', 'i:ok:' . $part['id']), Kb::btn('✖️ رد', 'i:no:' . $part['id'])]])
        );
    }

    /** @param array<string,mixed> $e */
    public function onRejected(array $e): void
    {
        if ((int)$e['friend_id'] > 0) {
            $plan = $this->repo()->raw((int)$e['plan_id']);
            $part = $this->repo()->part((int)$e['part_id']);
            if ($plan && $part) {
                $this->notifier()->send((int)$e['friend_id'], '✖️ اعلام پرداخت تو برای ' . PlanView::partTitle($plan + ['seq' => $part['seq']]) . ' تایید نشد. اگر اشتباه شده با او هماهنگ کن.');
            }
        }
    }

    /** @param array<string,mixed> $e */
    public function onPaid(array $e): void
    {
        $plan = $this->repo()->raw((int)$e['plan_id']);
        $part = $this->repo()->part((int)$e['part_id']);
        if ($plan === null || $part === null || !$plan['shared'] || $plan['direction'] !== 'lent' || $plan['contact_id'] === null) {
            return;
        }
        foreach ($this->repo()->sharedUserIds((int)$plan['contact_id']) as $friendId) {
            $this->notifier()->send($friendId, '✅ پرداخت ' . PlanView::partTitle($plan + ['seq' => $part['seq']]) . ' تایید و ثبت شد.'
                . ($e['closed'] ? "\n🎉 همه‌ی اقساط این مورد پرداخت شد." : ''));
        }
    }

    /** @param array<string,mixed> $e */
    public function onPlanCreated(array $e): void
    {
        $plan = $this->repo()->raw((int)$e['plan_id']);
        if ($plan === null || !$plan['shared'] || $plan['contact_id'] === null) {
            return;
        }
        $recipients = $this->repo()->sharedUserIds((int)$plan['contact_id']);
        if ($recipients === []) {
            return;
        }
        $owner = UserRepo::displayName($this->users()->find((int)$plan['user_id']));
        $parts = $this->repo()->parts((int)$plan['id']);
        $first = $parts[0] ?? null;
        $you = $plan['direction'] === 'lent' ? 'تو باید پرداخت کنی' : 'او باید به تو پرداخت کند';
        $t = '📅 <b>' . Text::e($owner) . '</b> برایت ' . PlanView::kind((string)$plan['kind']) . ' «' . Text::e((string)$plan['title']) . '» ثبت کرد'
            . ' (' . $you . ")\n💰 جمع: " . Money::format((int)$plan['total']) . ' تومان در ' . Fa::digits((string)$plan['n_parts']) . ' قسط'
            . ($first ? "\n📅 اولین سررسید: " . PlanView::due((string)$first['due_date']) : '')
            . "\nیادآوری‌ها را همین‌جا می‌گیری و بعد از پرداخت با «✅ پرداخت کردم» خبر می‌دهی.";
        foreach ($recipients as $friendId) {
            $this->notifier()->send($friendId, $t, Kb::inline([[Kb::btn('📅 اقساط من', 'i:list')]]));
        }
    }
}

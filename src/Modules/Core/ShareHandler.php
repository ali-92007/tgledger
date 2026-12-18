<?php
declare(strict_types=1);

namespace App\Modules\Core;

use App\Core\EventBus;
use App\Core\Router;
use App\Repo\UserRepo;
use App\Service\OrganizationInvoiceService;
use App\Support\Fa;
use App\Support\Money;
use App\Support\Text;
use App\Support\UserError;
use App\Support\View;
use App\Telegram\Ctx;
use App\Telegram\Kb;

/**
 * The friend side: accept an invite, see your balance with someone, announce a payment (claim).
 * The owner side: approve / reject claims. Also DM notifications triggered by ledger events.
 */
final class ShareHandler extends BaseHandler
{
    public function register(Router $r): void
    {
        $r->startPayload('i_', [$this, 'onInvite']);
        $r->callback('l:acc', [$this, 'acceptInvite']);
        $r->callback('l:no', [$this, 'declineInvite']);

        $r->command(['myaccounts', 'shared', 'mine'], fn(Ctx $c) => $this->accounts($c));
        $r->callback('f:list', fn(Ctx $c) => $this->accounts($c));
        $r->callback('f:v', fn(Ctx $c, array $a) => $this->card($c, (int)($a[0] ?? 0)));
        $r->callback('f:s', fn(Ctx $c, array $a) => $this->statement($c, (int)($a[0] ?? 0), (int)($a[1] ?? 1)));
        $r->callback('f:leave', [$this, 'leave']);
        $r->callback('f:pay', fn(Ctx $c, array $a) => $this->beginClaim($c, (int)($a[0] ?? 0), null, null));
        $r->callback('f:pick', [$this, 'pickAccountForClaim']);

        $r->command('paid', [$this, 'paidCommand']);
        $r->state('claim_amount', [$this, 'onClaimAmount']);
        $r->state('claim_reason', [$this, 'onClaimReason']);

        $r->command(['pending', 'claims'], fn(Ctx $c) => $this->pending($c));
        $r->callback('c:list', fn(Ctx $c) => $this->pending($c));
        $r->callback('c:ok', fn(Ctx $c, array $a) => $this->approve($c, (int)($a[0] ?? 0)));
        $r->callback('c:no', fn(Ctx $c, array $a) => $this->reject($c, (int)($a[0] ?? 0)));

        $bus = $this->di->get(EventBus::class);
        $bus->on('tx.recorded', [$this, 'onTxRecorded']);
        $bus->on('tx.voided', [$this, 'onTxVoided']);
        $bus->on('claim.created', [$this, 'onClaimCreated']);
        $bus->on('claim.approved', [$this, 'onClaimApproved']);
        $bus->on('claim.rejected', [$this, 'onClaimRejected']);
    }

    // ---- invite ------------------------------------------------------------------------------

    public function onInvite(Ctx $c, string $token): void
    {
        if (!$c->isPrivate) {
            return;
        }
        try {
            $inv = $this->links()->peek($token);
        } catch (UserError $e) {
            $c->reply('⚠️ ' . Text::e($e->getMessage()));
            return;
        }
        $owner = Text::e(UserRepo::displayName($inv));
        $account = Text::e((string)$inv['contact_name']);
        $c->reply(
            "🤝 <b>{$owner}</b> می‌خواهد حساب «<b>{$account}</b>» را در این ربات با تو به اشتراک بگذارد.\n\n"
            . "اگر قبول کنی:\n• مانده و تراکنش‌های حسابت با او را می‌بینی\n• می‌توانی «پرداخت کردم» اعلام کنی؛ فقط بعد از تایید خودِ او ثبت می‌شود\n• هیچ دسترسی‌ای به بقیه حساب‌های او یا ویرایش دفترش نداری\n\n"
            . 'خودت هم می‌توانی دفتر شخصی خودت را بسازی (/start).',
            Kb::inline([
                [Kb::btn('✅ قبول می‌کنم', 'l:acc:' . $token), Kb::btn('❌ نه', 'l:no:' . $token)],
                [Kb::btn('👤 ثبت مشخصات شخصی (اختیاری)', 'm:profile')],
            ])
        );
    }

    public function acceptInvite(Ctx $c, array $a): void
    {
        try {
            $inv = $this->links()->accept($c->userId, (string)($a[0] ?? ''));
        } catch (UserError $e) {
            $c->answer($e->getMessage(), true);
            return;
        }
        $c->answer('وصل شد ✅');
        $c->edit('✅ وصل شدی! حالا می‌توانی حسابت را ببینی.', Kb::inline([[Kb::btn('🤝 حساب من نزد دیگران', 'f:list'), Kb::btn('🏠 منو', 'm:home')]]));
        $this->notifier()->send((int)$inv['owner_id'], '🔗 <b>' . Text::e($c->displayName()) . '</b> دعوتت را قبول کرد و به «' . Text::e((string)$inv['contact_name']) . '» وصل شد.');
    }

    public function declineInvite(Ctx $c, array $a): void
    {
        $c->answer('رد شد');
        $c->edit('باشه، لینک رد شد.');
    }

    // ---- friend views ------------------------------------------------------------------------

    public function accounts(Ctx $c): void
    {
        $list = $this->contacts()->sharedFor($c->userId);
        if ($list === []) {
            $c->edit('هنوز کسی حسابی با تو به اشتراک نگذاشته.', Kb::inline([[Kb::btn('🏠 منو', 'm:home')]]));
            return;
        }
        $btns = [];
        foreach ($list as $s) {
            $name = $s['contact_type'] === 'organization' ? (string)$s['name'] : UserRepo::displayName($s);
            $btns[] = Kb::btn('🤝 ' . $name . ' · ' . View::short((int)$s['balance'], true), 'f:v:' . $s['id']);
        }
        $rows = Kb::grid($btns, 1);
        $rows[] = [Kb::btn('🏠 منو', 'm:home')];
        $c->edit('🤝 <b>حساب‌های من نزد دیگران</b>', Kb::inline($rows));
    }

    public function card(Ctx $c, int $contactId): void
    {
        $s = $this->contacts()->findShared($c->userId, $contactId);
        if ($s === null) {
            $c->answer('این حساب دیگر فعال نیست', true);
            return;
        }
        $owner = $s['contact_type'] === 'organization' ? (string)$s['name'] : UserRepo::displayName($s);
        $t = '🤝 <b>حساب تو با ' . Text::e($owner) . "</b>\n" . View::friendBalance($owner, (int)$s['balance']) . "\n";
        $last = $this->ledger()->sharedStatementPage($c->userId, $contactId, 1, 3);
        if ($last['rows'] !== []) {
            $t .= "\n🕘 <b>آخرین تراکنش‌ها</b>\n" . implode("\n", array_map(static fn($r) => View::txLine($r, false, true), $last['rows']));
        }
        $c->edit($t, Kb::inline([
            [Kb::btn('💸 پرداخت کردم', 'f:pay:' . $contactId), Kb::btn('📒 صورت‌حساب', "f:s:{$contactId}:1")],
            [Kb::btn('🚪 خروج از اشتراک', 'f:leave:' . $contactId), Kb::btn('🔙 برگشت', 'f:list')],
        ]));
    }

    public function statement(Ctx $c, int $contactId, int $page): void
    {
        $s = $this->contacts()->findShared($c->userId, $contactId);
        if ($s === null) {
            $c->answer('این حساب دیگر فعال نیست', true);
            return;
        }
        $c->answer();
        $res = $this->ledger()->sharedStatementPage($c->userId, $contactId, $page);
        $owner = $s['contact_type'] === 'organization' ? (string)$s['name'] : UserRepo::displayName($s);
        $t = '📒 <b>صورت‌حساب با ' . Text::e($owner) . "</b>\n" . View::friendBalance($owner, (int)$s['balance'])
            . ($res['rows'] === [] ? "\n\nهنوز تراکنشی نیست." : "\n\n" . implode("\n\n", array_map(static fn($r) => View::txLine($r, false, true), $res['rows'])));
        $nav = [];
        if ($res['pages'] > 1) {
            $nav[] = [
                Kb::btn('◀️ جدیدتر', "f:s:{$contactId}:" . max(1, $res['page'] - 1)),
                Kb::btn(Fa::digits($res['page'] . '/' . $res['pages']), 'm:noop'),
                Kb::btn('قدیمی‌تر ▶️', "f:s:{$contactId}:" . min($res['pages'], $res['page'] + 1)),
            ];
        }
        $nav[] = [Kb::btn('🔙 برگشت', 'f:v:' . $contactId)];
        $c->edit($t, Kb::inline($nav));
    }

    public function leave(Ctx $c, array $a): void
    {
        $ok = $this->contacts()->unlinkByFriend($c->userId, (int)($a[0] ?? 0));
        $c->answer($ok ? 'از اشتراک خارج شدی' : 'پیدا نشد', !$ok);
        $this->accounts($c);
    }

    // ---- claims (friend announces a payment) ---------------------------------------------------

    public function paidCommand(Ctx $c): void
    {
        $shared = $this->contacts()->sharedFor($c->userId);
        if ($shared === []) {
            $c->reply('کسی حسابی با تو به اشتراک نگذاشته؛ اول باید لینک دعوت بگیری.');
            return;
        }
        $tokens = Fa::tokens($c->args);
        $parsed = $tokens ? Money::parseAt($tokens, 0) : null;
        $amount = $parsed[0] ?? null;
        $reason = $parsed ? trim(implode(' ', array_slice($tokens, $parsed[1]))) : null;

        if (count($shared) === 1) {
            $this->beginClaim($c, (int)$shared[0]['id'], $amount, $reason === '' ? null : $reason);
            return;
        }
        $c->setState('claim_pick', ['amount' => $amount, 'reason' => $reason]);
        $btns = [];
        foreach ($shared as $s) {
            $name = $s['contact_type'] === 'organization' ? (string)$s['name'] : UserRepo::displayName($s);
            $btns[] = Kb::btn('🤝 ' . $name, 'f:pick:' . $s['id']);
        }
        $c->reply('به کدام حساب پرداخت کردی؟', Kb::inline(array_merge(Kb::grid($btns, 1), [[Kb::btn('✖️ انصراف', 'm:cancel')]])));
    }

    public function pickAccountForClaim(Ctx $c, array $a): void
    {
        $st = $c->state();
        $d = ($st && $st['name'] === 'claim_pick') ? $st['data'] : [];
        $c->answer();
        $this->beginClaim($c, (int)($a[0] ?? 0), isset($d['amount']) ? (int)$d['amount'] : null, $d['reason'] ?? null);
    }

    public function beginClaim(Ctx $c, int $contactId, ?int $amount, ?string $reason): void
    {
        $s = $this->contacts()->findShared($c->userId, $contactId);
        if ($s === null) {
            $c->answer('این حساب فعال نیست', true);
            return;
        }
        $c->answer();
        $ownerName = $s['contact_type'] === 'organization' ? (string)$s['name'] : UserRepo::displayName($s);
        $owner = Text::e($ownerName);
        if ($amount === null) {
            $c->setState('claim_amount', ['cid' => $contactId]);
            $c->ask("💸 چقدر به <b>{$owner}</b> پرداخت کردی؟\nمثلاً <code>1 میلیون</code> یا با علت: <code>500 هزار بابت شام</code>");
            return;
        }
        if ($reason === null || $reason === '') {
            $c->setState('claim_reason', ['cid' => $contactId, 'amount' => $amount]);
            $c->ask('📝 بابت چی؟ (یا <code>-</code> برای بدون علت)');
            return;
        }
        $this->submitClaim($c, $contactId, $amount, $reason);
    }

    /** @param array<string,mixed> $data */
    public function onClaimAmount(Ctx $c, array $data): void
    {
        $tokens = Fa::tokens((string)$c->text);
        $parsed = Money::parseAt($tokens, 0);
        if ($parsed === null) {
            $c->reply('⚠️ مبلغ را نفهمیدم. مثل: <code>1 میلیون</code> · <code>500 هزار</code>');
            return;
        }
        $reason = trim(implode(' ', array_slice($tokens, $parsed[1])));
        $this->beginClaim($c, (int)$data['cid'], $parsed[0], $reason === '' ? null : $reason);
    }

    /** @param array<string,mixed> $data */
    public function onClaimReason(Ctx $c, array $data): void
    {
        $text = trim((string)$c->text);
        $this->submitClaim($c, (int)$data['cid'], (int)$data['amount'], in_array($text, ['-', '.'], true) ? null : $text);
    }

    private function submitClaim(Ctx $c, int $contactId, int $amount, ?string $reason): void
    {
        try {
            $claim = $this->claims()->create($c->userId, $contactId, $amount, $reason);
        } catch (UserError $e) {
            $c->reply('⚠️ ' . Text::e($e->getMessage()));
            return;
        }
        $c->clearState();
        $s = $this->contacts()->findShared($c->userId, $contactId);
        $owner = Text::e(UserRepo::displayName($s ?? []) ?: 'او');
        $c->reply(
            '📨 اعلام پرداخت <b>' . View::amount($amount) . "</b> برای <b>{$owner}</b> ارسال شد.\nبعد از تایید او در حسابت ثبت می‌شود. (درخواست <code>#{$claim['id']}</code>)",
            Kb::inline([[Kb::btn('🤝 حساب من', 'f:v:' . $contactId)]])
        );
    }

    // ---- owner approves / rejects --------------------------------------------------------------

    public function pending(Ctx $c): void
    {
        $list = $this->claimRepo()->pendingFor($c->userId);
        if ($list === []) {
            $c->edit('✅ درخواست منتظر تاییدی نداری.', Kb::inline([[Kb::btn('🏠 منو', 'm:home')]]));
            return;
        }
        $c->edit('🔔 <b>درخواست‌های منتظر تایید</b> — برای هرکدام پیام جدا فرستادم 👇', Kb::inline([[Kb::btn('🏠 منو', 'm:home')]]));
        foreach ($list as $cl) {
            $c->reply($this->claimText($cl), $this->claimKeyboard((int)$cl['id']));
        }
    }

    public function approve(Ctx $c, int $claimId): void
    {
        try {
            $r = $this->claims()->approve($c->userId, $claimId);
        } catch (UserError $e) {
            $c->answer($e->getMessage(), true);
            return;
        }
        $c->answer('تایید و ثبت شد ✅');
        $name = (string)$r['claim']['contact_name'];
        $c->edit(
            '✅ <b>تایید شد</b> — ' . View::amount((int)$r['claim']['amount']) . ' از بدهی <b>' . Text::e($name) . "</b> کم شد.\n" . View::ownerBalance($name, (int)$r['tx']['balance']),
            Kb::inline([[Kb::btn('📒 صورت‌حساب', 's:' . $r['claim']['contact_id'] . ':1'), Kb::btn('↩️ لغو', 't:v:' . $r['tx']['id'])]])
        );
    }

    public function reject(Ctx $c, int $claimId): void
    {
        try {
            $claim = $this->claims()->reject($c->userId, $claimId);
        } catch (UserError $e) {
            $c->answer($e->getMessage(), true);
            return;
        }
        $c->answer('رد شد');
        $c->edit('❌ <b>رد شد</b> — ' . View::amount((int)$claim['amount']) . ' از طرف ' . Text::e((string)$claim['contact_name']) . '.');
    }

    // ---- event listeners (DMs) -----------------------------------------------------------------

    /** @param array<string,mixed> $p */
    public function onTxRecorded(array $p): void
    {
        $contact = $this->contacts()->raw((int)$p['contact_id']);
        if ($contact === null) {
            return;
        }
        if ($p['source'] !== 'claim' && $contact['notify']) {
            $recipients = $this->contacts()->shareRecipients((int)$contact['id']);
            if ($recipients !== []) {
                $owner = Text::e(UserRepo::displayName($this->users()->find((int)$p['user_id'])));
                $line = $p['type'] === 'add'
                    ? "➕ <b>{$owner}</b> مبلغ <b>" . View::amount((int)$p['amount']) . '</b> به بدهی تو اضافه کرد'
                    : "➖ <b>{$owner}</b> مبلغ <b>" . View::amount((int)$p['amount']) . '</b> از بدهی تو کم کرد';
                foreach ($recipients as $recipient) {
                    $this->notifier()->send(
                        $recipient,
                        "📌 {$line}\n📝 علت: " . ($p['reason'] !== null ? Text::e((string)$p['reason']) : '—') . "\n━━━━━━━━━━\n"
                        . View::friendBalance(UserRepo::displayName($this->users()->find((int)$p['user_id'])), (int)$p['balance']),
                        Kb::inline([[Kb::btn('🤝 حساب من', 'f:v:' . $contact['id'])]])
                    );
                }
            }
        }
        if ($contact['contact_type'] === 'organization' && $p['source'] !== 'invoice') {
            $this->di->get(OrganizationInvoiceService::class)->send($p);
        }
    }

    /** @param array<string,mixed> $p */
    public function onTxVoided(array $p): void
    {
        $contact = $this->contacts()->raw((int)$p['contact_id']);
        if ($contact === null || !$contact['notify']) {
            return;
        }
        $recipients = $this->contacts()->shareRecipients((int)$contact['id']);
        if ($recipients === []) {
            return;
        }
        $owner = UserRepo::displayName($this->users()->find((int)$p['user_id']));
        foreach ($recipients as $recipient) {
            $this->notifier()->send(
                $recipient,
                '↩️ یک تراکنش (' . View::amount(abs((int)$p['delta'])) . ') از حساب تو با <b>' . Text::e($owner) . "</b> لغو شد.\n"
                . View::friendBalance($owner, (int)$p['balance'])
            );
        }
    }

    /** @param array<string,mixed> $p */
    public function onClaimCreated(array $p): void
    {
        $cl = $this->claimRepo()->find((int)$p['claim_id']);
        if ($cl === null) {
            return;
        }
        $this->notifier()->send((int)$cl['owner_id'], $this->claimText($cl), $this->claimKeyboard((int)$cl['id']));
    }

    /** @param array<string,mixed> $p */
    public function onClaimApproved(array $p): void
    {
        $cl = $this->claimRepo()->find((int)$p['claim_id']);
        if ($cl === null) {
            return;
        }
        $owner = UserRepo::displayName($this->users()->find((int)$cl['owner_id']));
        $this->notifier()->send(
            (int)$cl['claimant_id'],
            '✅ پرداخت <b>' . View::amount((int)$cl['amount']) . '</b> تو توسط <b>' . Text::e($owner) . " </b>تایید شد.\n"
            . View::friendBalance($owner, (int)$p['balance'])
        );
    }

    /** @param array<string,mixed> $p */
    public function onClaimRejected(array $p): void
    {
        $cl = $this->claimRepo()->find((int)$p['claim_id']);
        if ($cl === null) {
            return;
        }
        $owner = UserRepo::displayName($this->users()->find((int)$cl['owner_id']));
        $this->notifier()->send(
            (int)$cl['claimant_id'],
            '❌ اعلام پرداخت <b>' . View::amount((int)$cl['amount']) . '</b> تو توسط <b>' . Text::e($owner) . '</b> تایید نشد. اگر اشتباهی شده با خودش صحبت کن.'
        );
    }

    /** @param array<string,mixed> $cl */
    private function claimText(array $cl): string
    {
        $who = Text::e(UserRepo::displayName($this->users()->find((int)$cl['claimant_id'])));
        $bal = $this->ledger()->balance((int)$cl['contact_id']);
        return "💸 <b>درخواست تایید پرداخت</b>\n\n<b>{$who}</b> می‌گوید <b>" . View::amount((int)$cl['amount']) . "</b> پرداخت کرده\n"
            . '👤 حساب: ' . Text::e((string)$cl['contact_name']) . "\n📝 علت: " . ($cl['reason'] !== null ? Text::e((string)$cl['reason']) : '—')
            . "\n\nمانده فعلی: " . View::short($bal) . "\n<i>با تایید تو، این مبلغ از بدهی‌اش کم می‌شود.</i>";
    }

    private function claimKeyboard(int $id): array
    {
        return Kb::inline([[Kb::btn('✅ تایید و ثبت', 'c:ok:' . $id), Kb::btn('❌ رد', 'c:no:' . $id)]]);
    }
}

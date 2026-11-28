<?php
declare(strict_types=1);

namespace App\Modules\Core;

use App\Core\Router;
use App\Support\Fa;
use App\Support\Money;
use App\Support\QuickEntry;
use App\Support\Text;
use App\Support\UserError;
use App\Support\View;
use App\Telegram\Ctx;
use App\Telegram\Kb;

/**
 * /add and /sub, both one-liner ("/add علی 2 میلیون بابت ناهار") and guided with buttons.
 * add = the person owes more · sub = the person owes less.
 */
final class EntryHandler extends BaseHandler
{
    public function register(Router $r): void
    {
        $r->command(['add', 'plus'], fn(Ctx $c) => $this->command($c, 'add'));
        $r->command(['sub', 'minus'], fn(Ctx $c) => $this->command($c, 'sub'));

        $r->callback('e:pick', fn(Ctx $c, array $a) => $this->picker($c, $this->type($a[0] ?? '')));
        $r->callback('e:go', fn(Ctx $c, array $a) => $this->go($c, $this->type($a[0] ?? ''), (int)($a[1] ?? 0)));
        $r->callback('e:use', fn(Ctx $c, array $a) => $this->usePending($c, (int)($a[0] ?? 0)));
        $r->callback('e:mk', [$this, 'createPending']);

        $r->state('e_amount', [$this, 'onAmount']);
        $r->state('e_reason', [$this, 'onReason']);
    }

    private function type(string $t): string
    {
        return $t === 'sub' ? 'sub' : 'add';
    }

    private function label(string $type): string
    {
        return $type === 'add' ? '➕ افزودن به حساب' : '➖ کسر از حساب';
    }

    public function command(Ctx $c, string $type): void
    {
        $args = trim($c->args);
        if ($args === '') {
            $this->picker($c, $type);
            return;
        }
        $q = QuickEntry::parse($args);
        $matches = $this->contacts()->search($c->userId, $q['name']);
        if (count($matches) === 1) {
            $this->proceed($c, $type, $matches[0], $q['amount'], $q['reason']);
            return;
        }

        $c->setState('e_pending', ['type' => $type, 'name' => $q['name'], 'amount' => $q['amount'], 'reason' => $q['reason']]);
        if ($matches === []) {
            $c->reply(
                '👤 «' . Text::e($q['name']) . '» را در لیستت پیدا نکردم. بسازمش و ادامه بدهم؟',
                Kb::inline([[Kb::btn('✅ بساز و ادامه', 'e:mk'), Kb::btn('✖️ نه', 'm:cancel')]])
            );
            return;
        }
        $btns = [];
        foreach (array_slice($matches, 0, 8) as $m) {
            $btns[] = Kb::btn('👤 ' . $m['name'], 'e:use:' . $m['id']);
        }
        $c->reply('چند نفر شبیه این هستند؛ کدام؟', Kb::inline(array_merge(Kb::grid($btns, 2), [[Kb::btn('✖️ انصراف', 'm:cancel')]])));
    }

    public function picker(Ctx $c, string $type): void
    {
        $people = $this->contacts()->listWithBalance($c->userId);
        $btns = [];
        foreach (array_slice($people, 0, 40) as $p) {
            $btns[] = Kb::btn('👤 ' . $p['name'], "e:go:{$type}:" . $p['id']);
        }
        $rows = Kb::grid($btns, 2);
        $rows[] = [Kb::btn('🆕 شخص جدید', 'p:new'), Kb::btn('🏠 منو', 'm:home')];
        $c->edit($this->label($type) . "\nبرای چه کسی؟" . ($people === [] ? "\n<i>هنوز کسی نداری؛ اول یک شخص بساز.</i>" : ''), Kb::inline($rows));
    }

    public function go(Ctx $c, string $type, int $contactId): void
    {
        $p = $this->contacts()->find($c->userId, $contactId);
        if ($p === null) {
            $c->answer('این شخص پیدا نشد', true);
            return;
        }
        $c->answer();
        $this->proceed($c, $type, $p, null, null);
    }

    public function usePending(Ctx $c, int $contactId): void
    {
        $st = $c->state();
        $p = $this->contacts()->find($c->userId, $contactId);
        if ($st === null || $st['name'] !== 'e_pending' || $p === null) {
            $c->answer('این درخواست منقضی شده؛ دوباره دستور را بزن.', true);
            return;
        }
        $c->answer();
        $d = $st['data'];
        $this->proceed($c, $this->type((string)$d['type']), $p, $d['amount'] !== null ? (int)$d['amount'] : null, $d['reason'] ?? null);
    }

    public function createPending(Ctx $c): void
    {
        $st = $c->state();
        if ($st === null || $st['name'] !== 'e_pending') {
            $c->answer('این درخواست منقضی شده؛ دوباره دستور را بزن.', true);
            return;
        }
        $c->answer();
        $d = $st['data'];
        $p = $this->contacts()->create($c->userId, (string)$d['name']);
        $this->proceed($c, $this->type((string)$d['type']), $p, $d['amount'] !== null ? (int)$d['amount'] : null, $d['reason'] ?? null);
    }

    /** @param array<string,mixed> $contact */
    private function proceed(Ctx $c, string $type, array $contact, ?int $amount, ?string $reason): void
    {
        $name = Text::e((string)$contact['name']);
        if ($amount === null) {
            $c->setState('e_amount', ['type' => $type, 'cid' => (int)$contact['id']]);
            $c->ask(
                $this->label($type) . " — <b>{$name}</b>\n"
                . "مبلغ را بنویس (مثلاً <code>2 میلیون</code> یا <code>500 هزار</code>).\n"
                . "می‌توانی علت را هم بعدش بنویسی: <code>2 میلیون بابت ناهار</code>"
            );
            return;
        }
        if ($reason === null || $reason === '') {
            $c->setState('e_reason', ['type' => $type, 'cid' => (int)$contact['id'], 'amount' => $amount]);
            $c->ask(
                $this->label($type) . " — <b>{$name}</b>: <b>" . View::amount($amount) . "</b>\n"
                . "📝 علت را بنویس (یا <code>-</code> برای بدون علت):"
            );
            return;
        }
        $this->record($c, $type, $contact, $amount, $reason);
    }

    /** @param array<string,mixed> $data */
    public function onAmount(Ctx $c, array $data): void
    {
        $tokens = Fa::tokens((string)$c->text);
        $parsed = Money::parseAt($tokens, 0);
        if ($parsed === null) {
            $c->reply('⚠️ مبلغ را نفهمیدم. مثل: <code>2 میلیون</code> · <code>500 هزار</code> · <code>2,500,000</code>');
            return;
        }
        $contact = $this->contacts()->find($c->userId, (int)$data['cid']);
        if ($contact === null) {
            $c->clearState();
            $c->reply('این شخص دیگر وجود ندارد.');
            return;
        }
        $reason = trim(implode(' ', array_slice($tokens, $parsed[1])));
        $this->proceed($c, $this->type((string)$data['type']), $contact, $parsed[0], $reason === '' ? null : $reason);
    }

    /** @param array<string,mixed> $data */
    public function onReason(Ctx $c, array $data): void
    {
        $contact = $this->contacts()->find($c->userId, (int)$data['cid']);
        if ($contact === null) {
            $c->clearState();
            $c->reply('این شخص دیگر وجود ندارد.');
            return;
        }
        $text = trim((string)$c->text);
        $this->record($c, $this->type((string)$data['type']), $contact, (int)$data['amount'], in_array($text, ['-', '.', '—'], true) ? null : $text);
    }

    /** @param array<string,mixed> $contact */
    private function record(Ctx $c, string $type, array $contact, int $amount, ?string $reason): void
    {
        try {
            $res = $this->ledger()->record($c->userId, (int)$contact['id'], $type, $amount, $reason);
        } catch (UserError $e) {
            $c->reply('⚠️ ' . Text::e($e->getMessage()));
            return;
        }
        $c->clearState();
        $name = Text::e((string)$contact['name']);
        $line = $type === 'add'
            ? '➕ <b>' . View::amount($amount) . "</b> به بدهی <b>{$name}</b> اضافه شد"
            : '➖ <b>' . View::amount($amount) . "</b> از بدهی <b>{$name}</b> کم شد";
        $cid = (int)$contact['id'];
        $c->reply(
            "✅ ثبت شد\n\n{$line}\n📝 علت: " . ($res['reason'] !== null ? Text::e($res['reason']) : '—')
            . "\n━━━━━━━━━━\n" . View::ownerBalance((string)$contact['name'], $res['balance']),
            Kb::inline([
                [Kb::btn('➕', "e:go:add:{$cid}"), Kb::btn('➖', "e:go:sub:{$cid}"), Kb::btn('📒 صورت‌حساب', "s:{$cid}:1")],
                [Kb::btn('↩️ لغو این تراکنش', 't:v:' . $res['id']), Kb::btn('🏠 منو', 'm:home')],
            ])
        );
    }
}

<?php
declare(strict_types=1);

namespace App\Modules\Core;

use App\Core\Logger;
use App\Core\Router;
use App\Service\SettlementService;
use App\Support\Fa;
use App\Support\Jalali;
use App\Support\Money;
use App\Support\Text;
use App\Support\UserError;
use App\Support\View;
use App\Telegram\Ctx;
use App\Telegram\Kb;

/** تسویه: close the current period of a person's account under a title; browse / export old periods. */
final class SettlementHandler extends BaseHandler
{
    private function svc(): SettlementService
    {
        return $this->di->get(SettlementService::class);
    }

    public function register(Router $r): void
    {
        $r->callback('z:ask', [$this, 'ask']);
        $r->callback('z:q', [$this, 'quick']);
        $r->callback('z:hist', [$this, 'history']);
        $r->callback('z:v', fn(Ctx $c, array $a) => $this->view($c, (int)($a[0] ?? 0), (int)($a[1] ?? 1)));
        $r->callback('z:x', fn(Ctx $c, array $a) => $this->export($c, (int)($a[0] ?? 0), null));
        $r->callback('z:xa', fn(Ctx $c, array $a) => $this->export($c, 0, (int)($a[0] ?? 0)));
        $r->callback('z:pdf', fn(Ctx $c, array $a) => $this->export($c, (int)($a[0] ?? 0), null, 'pdf'));
        $r->callback('z:pa', fn(Ctx $c, array $a) => $this->export($c, 0, (int)($a[0] ?? 0), 'pdf'));
        $r->state('z_title', [$this, 'onTitle']);
        $r->command(['settle', 'tasvie'], [$this, 'command']);

        $this->di->get(\App\Core\EventBus::class)->on('settlement.created', [$this, 'onSettled']);
    }

    public function command(Ctx $c): void
    {
        if ($c->args === '') {
            $c->reply('فرمت: <code>/settle علی</code> — بعد عنوان تسویه را می‌پرسم. (فقط وقتی مانده‌ی علی صفر است)');
            return;
        }
        if ($p = $this->resolveContact($c, $c->args, 'z:ask')) {
            $this->ask($c, [(string)$p['id']]);
        }
    }

    public function ask(Ctx $c, array $a): void
    {
        $id = (int)($a[0] ?? 0);
        $p = $this->contacts()->find($c->userId, $id);
        if ($p === null) {
            $c->answer('این شخص پیدا نشد', true);
            return;
        }
        $st = $this->svc()->status($c->userId, $id);
        if (!$st['ok']) {
            $msg = $st['balance'] !== 0
                ? 'مانده‌ی حساب صفر نیست (' . View::short($st['balance']) . ')؛ تسویه فقط با مانده‌ی صفر ممکن است.'
                : (string)$st['reason'];
            $c->answer($msg, true);
            return;
        }
        $c->answer();
        $c->setState('z_title', ['id' => $id]);
        $default = 'تسویه ' . Jalali::monthYear();
        $c->ask(
            '✅ <b>تسویه با ' . Text::e((string)$p['name']) . "</b>\n"
            . Fa::digits((string)$st['open_count']) . " تراکنش جاری بسته و بایگانی می‌شود؛ از این به بعد صورت‌حساب و اکسل فقط تراکنش‌های جدید را نشان می‌دهد و این دوره با عنوانش در «تسویه‌های قبلی» می‌ماند.\n\n"
            . 'یک عنوان بنویس (مثلاً «' . Text::e($default) . '») یا دکمه‌ی پایین را بزن:',
            Kb::inline([[Kb::btn('✅ ' . $default, 'z:q:' . $id)], [Kb::btn('✖️ انصراف', 'm:cancel')]])
        );
    }

    public function quick(Ctx $c, array $a): void
    {
        $this->settle($c, (int)($a[0] ?? 0), 'تسویه ' . Jalali::monthYear());
    }

    /** @param array<string,mixed> $data */
    public function onTitle(Ctx $c, array $data): void
    {
        $this->settle($c, (int)$data['id'], (string)$c->text);
    }

    private function settle(Ctx $c, int $contactId, string $title): void
    {
        try {
            $row = $this->svc()->settle($c->userId, $contactId, $title);
        } catch (UserError $e) {
            $c->answer();
            $c->reply('⚠️ ' . Text::e($e->getMessage()));
            return;
        }
        $c->clearState();
        $c->answer('تسویه شد');
        $c->reply(
            '✅ <b>' . Text::e((string)$row['title']) . '</b> ثبت شد — ' . Fa::digits((string)$row['tx_count']) . ' تراکنش با «' . Text::e((string)$row['contact_name'])
            . "» بایگانی شد.\nحساب از صفر شروع می‌شود.",
            Kb::inline([
                [Kb::btn('📚 تسویه‌های قبلی', 'z:hist:' . $contactId), Kb::btn('👤 کارت شخص', 'p:v:' . $contactId)],
                [Kb::btn('🏠 منو', 'm:home')],
            ])
        );
    }

    public function history(Ctx $c, array $a): void
    {
        $id = (int)($a[0] ?? 0);
        $p = $this->contacts()->find($c->userId, $id);
        if ($p === null) {
            $c->answer('پیدا نشد', true);
            return;
        }
        $c->answer();
        $rows = $this->svc()->list($c->userId, $id);
        if ($rows === []) {
            $c->edit('هنوز تسویه‌ای با ' . Text::e((string)$p['name']) . ' ثبت نشده.', Kb::inline([[Kb::btn('🔙 کارت شخص', 'p:v:' . $id)]]));
            return;
        }
        $btns = [];
        foreach (array_slice($rows, 0, 30) as $s) {
            $btns[] = [Kb::btn('📦 ' . $s['title'] . ' · ' . Fa::digits((string)$s['tx_count']) . ' ردیف', 'z:v:' . $s['id'] . ':1')];
        }
        $btns[] = [Kb::btn('📤 اکسل همه‌ی دوره‌ها', 'z:xa:' . $id)];
        if ($p['contact_type'] === 'organization') {
            $btns[] = [Kb::btn('📄 PDF همه‌ی دوره‌ها', 'z:pa:' . $id)];
        }
        $btns[] = [Kb::btn('🔙 کارت شخص', 'p:v:' . $id)];
        $c->edit('📚 <b>تسویه‌های ' . Text::e((string)$p['name']) . "</b>\nیکی را انتخاب کن تا گزارشش را ببینی یا اکسلش را بگیری:", Kb::inline($btns));
    }

    public function view(Ctx $c, int $sid, int $page): void
    {
        $s = $this->svc()->find($c->userId, $sid);
        if ($s === null) {
            $c->answer('پیدا نشد', true);
            return;
        }
        $c->answer();
        $res = $this->ledger()->statementPage($c->userId, (int)$s['contact_id'], $page, 8, $sid);
        $head = '📦 <b>' . Text::e((string)$s['title']) . "</b>\n" . Jalali::long((int)$s['created_at']) . ' · ' . Fa::digits((string)$s['tx_count']) . ' تراکنش'
            . "\nجمع افزایش: " . Money::format((int)$s['total_add']) . ' · جمع کاهش: ' . Money::format((int)$s['total_sub']);
        $body = "\n\n" . implode("\n\n", array_map(static fn($r) => View::txLine($r), $res['rows']));
        $nav = [];
        if ($res['pages'] > 1) {
            $nav[] = [
                Kb::btn('◀️ جدیدتر', "z:v:{$sid}:" . max(1, $res['page'] - 1)),
                Kb::btn(Fa::digits($res['page'] . '/' . $res['pages']), 'm:noop'),
                Kb::btn('قدیمی‌تر ▶️', "z:v:{$sid}:" . min($res['pages'], $res['page'] + 1)),
            ];
        }
        $exportButtons = [Kb::btn('📤 اکسل این دوره', 'z:x:' . $sid)];
        $contact = $this->contacts()->find($c->userId, (int)$s['contact_id']);
        if ($contact !== null && $contact['contact_type'] === 'organization') {
            $exportButtons[] = Kb::btn('📄 PDF این دوره', 'z:pdf:' . $sid);
        }
        $exportButtons[] = Kb::btn('🔙 تسویه‌ها', 'z:hist:' . $s['contact_id']);
        $nav[] = $exportButtons;
        $c->edit($head . $body, Kb::inline($nav));
    }

    private function export(Ctx $c, int $sid, ?int $allFor, string $format = 'excel'): void
    {
        try {
            if ($format === 'pdf') {
                $contactId = $allFor;
                if ($contactId === null) {
                    $settlement = $this->svc()->find($c->userId, $sid);
                    if ($settlement === null) {
                        throw new UserError('این تسویه پیدا نشد.');
                    }
                    $contactId = (int)$settlement['contact_id'];
                }
                $contact = $this->contacts()->find($c->userId, $contactId);
                if ($contact === null || $contact['contact_type'] !== 'organization') {
                    throw new UserError('PDF صورت‌حساب فقط برای سازمان‌ها در دسترس است.');
                }
            }
        } catch (UserError $e) {
            $c->answer('⚠️ ' . $e->getMessage(), true);
            return;
        }
        $c->answer($format === 'pdf' ? 'در حال ساخت PDF…' : 'در حال ساخت فایل…');
        try {
            $file = $allFor !== null
                ? $this->exports()->ledger($c->userId, $allFor, 'all', $format)
                : $this->exports()->ledger($c->userId, null, $sid, $format);
        } catch (UserError $e) {
            $c->reply('⚠️ ' . Text::e($e->getMessage()));
            return;
        }
        try {
            $label = $format === 'pdf' ? '📄 PDF' : '📤';
            $c->sendDocument($file['path'], $file['filename'], $label . ' · ' . Fa::digits((string)$file['rows']) . ' تراکنش');
        } finally {
            if (is_file($file['path']) && !@unlink($file['path'])) {
                Logger::error('could not delete export ' . $file['path']);
            }
        }
    }

    // ---- DM to the linked friend ---------------------------------------------------------------

    /** @param array<string,mixed> $e */
    public function onSettled(array $e): void
    {
        $contact = $this->contacts()->raw((int)$e['contact_id']);
        if ($contact === null || !$contact['notify']) {
            return;
        }
        $recipients = $this->contacts()->shareRecipients((int)$contact['id']);
        if ($recipients === []) {
            return;
        }
        $owner = \App\Repo\UserRepo::displayName($this->users()->find((int)$e['user_id']));
        foreach ($recipients as $recipient) {
            $this->notifier()->send(
                $recipient,
                '✅ حساب شما با <b>' . Text::e($owner) . '</b> تسویه شد: <b>' . Text::e((string)$e['title']) . '</b>'
            );
        }
    }
}

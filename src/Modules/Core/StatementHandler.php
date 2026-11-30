<?php
declare(strict_types=1);

namespace App\Modules\Core;

use App\Core\Logger;
use App\Core\Router;
use App\Support\Fa;
use App\Support\Text;
use App\Support\UserError;
use App\Support\View;
use App\Telegram\Ctx;
use App\Telegram\Kb;

/** Statements (per person / all), undo, Excel export. */
final class StatementHandler extends BaseHandler
{
    public function register(Router $r): void
    {
        $r->command(['statement', 'st', 'log', 'tx'], [$this, 'statementCommand']);
        $r->command(['export', 'excel', 'xlsx'], [$this, 'exportCommand']);
        $r->command('undo', fn(Ctx $c) => $this->undoLast($c));

        $r->callback('s:pick', [$this, 'pickStatement']);
        $r->callback('s', fn(Ctx $c, array $a) => $this->show($c, (int)($a[0] ?? 0), (int)($a[1] ?? 1)));
        $r->callback('s:pdf', fn(Ctx $c, array $a) => $this->exportPdf($c, (int)($a[0] ?? 0)));
        $r->callback('x:pick', [$this, 'pickExport']);
        $r->callback('x', fn(Ctx $c, array $a) => $this->export($c, (int)($a[0] ?? 0)));
        $r->callback('t:v', fn(Ctx $c, array $a) => $this->void($c, (int)($a[0] ?? 0)));
        $r->callback('t:last', fn(Ctx $c) => $this->undoLast($c));
    }

    // ---- statement ---------------------------------------------------------------------------

    public function statementCommand(Ctx $c): void
    {
        if ($c->args === '') {
            $this->pickStatement($c);
            return;
        }
        if ($p = $this->resolveContact($c, $c->args, 's')) {
            $this->show($c, (int)$p['id'], 1);
        }
    }

    public function pickStatement(Ctx $c): void
    {
        $btns = [Kb::btn('📚 همه', 's:0:1')];
        foreach (array_slice($this->contacts()->listWithBalance($c->userId), 0, 40) as $p) {
            $btns[] = Kb::btn('👤 ' . $p['name'], "s:{$p['id']}:1");
        }
        $rows = Kb::grid($btns, 2);
        $rows[] = [Kb::btn('🏠 منو', 'm:home')];
        $c->edit('📒 صورت‌حساب چه کسی؟', Kb::inline($rows));
    }

    public function show(Ctx $c, int $contactId, int $page): void
    {
        $c->answer();
        $contact = null;
        if ($contactId > 0) {
            $contact = $this->contacts()->find($c->userId, $contactId);
            if ($contact === null) {
                $c->reply('این شخص پیدا نشد.');
                return;
            }
        }
        $res = $this->ledger()->statementPage($c->userId, $contactId ?: null, $page);
        $head = $contact
            ? '📒 <b>صورت‌حساب ' . Text::e((string)$contact['name']) . "</b>\n" . View::ownerBalance((string)$contact['name'], $this->ledger()->balance($contactId))
            : '📒 <b>همه تراکنش‌ها</b>';
        $body = $res['rows'] === []
            ? "\n\nهنوز تراکنشی ثبت نشده."
            : "\n\n" . implode("\n\n", array_map(static fn($r) => View::txLine($r, $contact === null), $res['rows']));

        $nav = [];
        if ($res['pages'] > 1) {
            $nav[] = [
                Kb::btn('◀️ جدیدتر', "s:{$contactId}:" . max(1, $res['page'] - 1)),
                Kb::btn(Fa::digits($res['page'] . '/' . $res['pages']), 'm:noop'),
                Kb::btn('قدیمی‌تر ▶️', "s:{$contactId}:" . min($res['pages'], $res['page'] + 1)),
            ];
        }
        $exportButtons = [Kb::btn('📤 اکسل', "x:{$contactId}")];
        if ($contact !== null && $contact['contact_type'] === 'organization') {
            $exportButtons[] = Kb::btn('📄 PDF', "s:pdf:{$contactId}");
        }
        $exportButtons[] = $contact ? Kb::btn('👤 کارت شخص', 'p:v:' . $contactId) : Kb::btn('🏠 منو', 'm:home');
        $nav[] = $exportButtons;
        $c->edit($head . $body, Kb::inline($nav));
    }

    public function exportPdf(Ctx $c, int $contactId): void
    {
        $contact = $this->contacts()->find($c->userId, $contactId);
        if ($contact === null || $contact['contact_type'] !== 'organization') {
            $c->answer('PDF صورت‌حساب فقط برای سازمان‌ها در دسترس است.', true);
            return;
        }
        $c->answer('در حال ساخت PDF…');
        try {
            $file = $this->exports()->ledger($c->userId, $contactId, null, 'pdf');
        } catch (UserError $e) {
            $c->reply('⚠️ ' . Text::e($e->getMessage()));
            return;
        }
        try {
            $c->sendDocument($file['path'], $file['filename'], '📄 PDF صورت‌حساب · ' . Fa::digits((string)$file['rows']) . ' تراکنش');
        } finally {
            if (is_file($file['path']) && !@unlink($file['path'])) {
                Logger::error('could not delete export ' . $file['path']);
            }
        }
    }

    // ---- undo --------------------------------------------------------------------------------

    public function undoLast(Ctx $c): void
    {
        $c->answer();
        $last = $this->ledger()->lastActive($c->userId);
        if ($last === null) {
            $c->reply('تراکنشی برای لغو نیست.');
            return;
        }
        $c->reply(
            "↩️ این تراکنش لغو شود؟\n\n" . View::txLine($last + ['contact_name' => $last['contact_name']], true),
            Kb::inline([[Kb::btn('✅ لغو کن', 't:v:' . $last['id']), Kb::btn('✖️ نه', 'm:cancel')]])
        );
    }

    public function void(Ctx $c, int $txId): void
    {
        $res = $this->ledger()->void($c->userId, $txId);
        if ($res === null) {
            $c->answer('قبلاً لغو شده یا پیدا نشد', true);
            return;
        }
        $c->answer('لغو شد');
        $c->edit(
            "↩️ تراکنش <code>#{$txId}</code> لغو شد.\n\n" . View::ownerBalance((string)$res['contact_name'], (int)$res['balance']),
            Kb::inline([[Kb::btn('📒 صورت‌حساب', 's:' . $res['contact_id'] . ':1'), Kb::btn('🏠 منو', 'm:home')]])
        );
    }

    // ---- export ------------------------------------------------------------------------------

    public function exportCommand(Ctx $c): void
    {
        if ($c->args === '') {
            $this->export($c, 0);
            return;
        }
        if ($p = $this->resolveContact($c, $c->args, 'x')) {
            $this->export($c, (int)$p['id']);
        }
    }

    public function pickExport(Ctx $c): void
    {
        $btns = [Kb::btn('📚 همه', 'x:0')];
        foreach (array_slice($this->contacts()->listWithBalance($c->userId), 0, 40) as $p) {
            $btns[] = Kb::btn('👤 ' . $p['name'], 'x:' . $p['id']);
        }
        $rows = Kb::grid($btns, 2);
        $rows[] = [Kb::btn('🏠 منو', 'm:home')];
        $c->edit('📤 اکسل چه کسی؟', Kb::inline($rows));
    }

    public function export(Ctx $c, int $contactId): void
    {
        $c->answer('در حال ساخت فایل…');
        try {
            $file = $this->exports()->ledger($c->userId, $contactId ?: null);
        } catch (UserError $e) {
            $c->reply('⚠️ ' . Text::e($e->getMessage()));
            return;
        }
        try {
            $c->sendDocument($file['path'], $file['filename'], '📤 ' . Fa::digits((string)$file['rows']) . ' تراکنش');
        } finally {
            if (is_file($file['path']) && !@unlink($file['path'])) {
                Logger::error('could not delete export ' . $file['path']);
            }
        }
    }
}

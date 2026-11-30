<?php
declare(strict_types=1);

namespace App\Modules\Core;

use App\Core\Router;
use App\Repo\UserRepo;
use App\Support\Fa;
use App\Support\Text;
use App\Support\UserError;
use App\Support\View;
use App\Telegram\Ctx;
use App\Telegram\Kb;

/** People management: /person …, list, card, rename, delete, invite link, notifications. */
final class PersonHandler extends BaseHandler
{
    private const PER_PAGE = 8;

    public function register(Router $r): void
    {
        $r->command(['person', 'persons', 'people'], [$this, 'command']);
        $r->command(['balance', 'bal'], [$this, 'balance']);

        $r->callback('p:list', fn(Ctx $c, array $a) => $this->listView($c, (int)($a[0] ?? 0)));
        $r->callback('p:new', [$this, 'askNew']);
        $r->callback('p:v', fn(Ctx $c, array $a) => $this->card($c, (int)($a[0] ?? 0)));
        $r->callback('p:ren', [$this, 'askRename']);
        $r->callback('p:del', [$this, 'confirmDelete']);
        $r->callback('p:delok', [$this, 'delete']);
        $r->callback('p:lnk', [$this, 'invite']);
        $r->callback('p:unl', [$this, 'unlink']);
        $r->callback('p:ntf', [$this, 'toggleNotify']);

        $r->state('p_new', [$this, 'onNewName']);
        $r->state('p_ren', [$this, 'onRename']);
    }

    // ---- commands ----------------------------------------------------------------------------

    public function command(Ctx $c): void
    {
        $t = Fa::tokens($c->args);
        if ($t === []) {
            $this->listView($c, 0);
            return;
        }
        $sub = Fa::norm($t[0]);
        $rest = trim(implode(' ', array_slice($t, 1)));

        if (in_array($sub, ['add', 'new', 'جدید', 'افزودن'], true)) {
            if ($rest === '') {
                $this->askNew($c);
                return;
            }
            $this->create($c, $rest);
        } elseif (in_array($sub, ['list', 'ls', 'لیست'], true)) {
            $this->listView($c, 0);
        } elseif (in_array($sub, ['del', 'delete', 'rm', 'حذف'], true)) {
            if ($p = $this->resolveContact($c, $rest, 'p:del')) {
                $this->confirmDelete($c, [(string)$p['id']]);
            }
        } elseif (in_array($sub, ['rename', 'ren', 'تغییر'], true)) {
            $parts = array_map('trim', explode('|', $rest, 2));
            if (count($parts) === 2 && $parts[1] !== '' && ($p = $this->resolveContact($c, $parts[0], 'p:ren'))) {
                $this->contacts()->rename($c->userId, (int)$p['id'], $parts[1]);
                $this->card($c, (int)$p['id']);
            } elseif (count($parts) < 2) {
                $c->reply('فرمت: <code>/person rename علی | اسم جدید</code>');
            }
        } elseif (in_array($sub, ['link', 'invite', 'لینک'], true)) {
            if ($p = $this->resolveContact($c, $rest, 'p:lnk')) {
                $this->invite($c, [(string)$p['id']]);
            }
        } elseif ($p = $this->resolveContact($c, $c->args, 'p:v')) {
            $this->card($c, (int)$p['id']);
        }
    }

    public function balance(Ctx $c): void
    {
        if ($c->args === '') {
            $this->di->get(HomeHandler::class)->summary($c);
            return;
        }
        if ($p = $this->resolveContact($c, $c->args, 'p:v')) {
            $this->card($c, (int)$p['id']);
        }
    }

    // ---- views -------------------------------------------------------------------------------

    public function listView(Ctx $c, int $page): void
    {
        $people = $this->contacts()->listWithBalance($c->userId);
        if ($people === []) {
            $c->edit('هنوز کسی اضافه نکردی.', Kb::inline([[Kb::btn('🆕 شخص جدید', 'p:new'), Kb::btn('🏠 منو', 'm:home')]]));
            return;
        }
        $pages = (int)ceil(count($people) / self::PER_PAGE);
        $page = min(max(0, $page), $pages - 1);
        $btns = [];
        foreach (array_slice($people, $page * self::PER_PAGE, self::PER_PAGE) as $p) {
            $icon = $p['contact_type'] === 'organization' ? '🏢 ' : ($p['linked_user_id'] ? '🔗 ' : '👤 ');
            $btns[] = Kb::btn($icon . $p['name'] . ' · ' . View::short((int)$p['balance']), 'p:v:' . $p['id']);
        }
        $rows = Kb::grid($btns, 1);
        if ($pages > 1) {
            $rows[] = [
                Kb::btn('◀️', 'p:list:' . max(0, $page - 1)),
                Kb::btn(\App\Support\Fa::digits(($page + 1) . '/' . $pages), 'm:noop'),
                Kb::btn('▶️', 'p:list:' . min($pages - 1, $page + 1)),
            ];
        }
        $rows[] = [Kb::btn('🆕 شخص جدید', 'p:new'), Kb::btn('🏠 منو', 'm:home')];
        $c->edit('👥 <b>افراد</b> — برای دیدن کارت روی اسم بزن:', Kb::inline($rows));
    }

    public function card(Ctx $c, int $id): void
    {
        $p = $this->contacts()->find($c->userId, $id);
        if ($p === null) {
            $c->answer('این شخص پیدا نشد', true);
            return;
        }
        $icon = $p['contact_type'] === 'organization' ? '🏢' : '👤';
        $t = $icon . ' <b>' . Text::e((string)$p['name']) . "</b>\n" . View::ownerBalance((string)$p['name'], $this->ledger()->balance($id)) . "\n";
        if ($p['contact_type'] === 'organization') {
            $members = $this->contacts()->membersForOwner($c->userId, $id);
            $t .= "\n🏢 سازمان · " . \App\Support\Fa::digits((string)count($members)) . " عضو — اعلان: " . ($p['notify'] ? 'روشن 🔔' : 'خاموش 🔕') . "\n";
        } elseif ($p['linked_user_id'] !== null) {
            $friend = $this->users()->find((int)$p['linked_user_id']);
            $t .= "\n🔗 متصل به <b>" . Text::e(UserRepo::displayName($friend)) . '</b> — اعلان: ' . ($p['notify'] ? 'روشن 🔔' : 'خاموش 🔕') . "\n";
        }
        $last = $this->ledger()->statementPage($c->userId, $id, 1, 3);
        if ($last['rows'] !== []) {
            $t .= "\n🕘 <b>آخرین تراکنش‌ها</b>\n" . implode("\n", array_map(static fn($r) => View::txLine($r), $last['rows']));
        }
        $linkBtn = $p['contact_type'] === 'organization'
            ? [Kb::btn('🔗 دعوت عضو', 'p:lnk:' . $id), Kb::btn('🔔 اعلان', 'p:ntf:' . $id), Kb::btn('❌ قطع همه', 'p:unl:' . $id)]
            : ($p['linked_user_id'] !== null
                ? [Kb::btn('🔔 اعلان', 'p:ntf:' . $id), Kb::btn('❌ قطع اتصال', 'p:unl:' . $id)]
                : [Kb::btn('🔗 لینک دعوت (دوست ببیند)', 'p:lnk:' . $id)]);
        $stl = $this->di->get(\App\Service\SettlementService::class);
        $stlRow = [];
        if ($stl->status($c->userId, $id)['ok']) {
            $stlRow[] = Kb::btn('✅ تسویه', 'z:ask:' . $id);
        }
        if (count($stl->list($c->userId, $id)) > 0) {
            $stlRow[] = Kb::btn('📚 تسویه‌های قبلی', 'z:hist:' . $id);
        }
        $statementButtons = [Kb::btn('📒 صورت‌حساب', "s:{$id}:1"), Kb::btn('📤 اکسل', "x:{$id}")];
        if ($p['contact_type'] === 'organization') {
            $statementButtons[] = Kb::btn('📄 PDF', "s:pdf:{$id}");
        }
        $c->edit($t, Kb::inline([
            [Kb::btn('➕ افزودن', "e:go:add:{$id}"), Kb::btn('➖ کسر', "e:go:sub:{$id}")],
            $statementButtons,
            $stlRow,
            $linkBtn,
            [Kb::btn('✏️ تغییر نام', 'p:ren:' . $id), Kb::btn('🗑 حذف', 'p:del:' . $id)],
            [Kb::btn('🔙 افراد', 'p:list:0'), Kb::btn('🏠 منو', 'm:home')],
        ]));
    }

    // ---- create ------------------------------------------------------------------------------

    public function askNew(Ctx $c): void
    {
        $c->answer();
        $c->setState('p_new');
        $c->ask('🆕 اسم شخص جدید را بنویس:');
    }

    /** @param array<string,mixed> $data */
    public function onNewName(Ctx $c, array $data): void
    {
        $this->create($c, (string)$c->text);
    }

    private function create(Ctx $c, string $name): void
    {
        try {
            $p = $this->contacts()->create($c->userId, $name);
        } catch (UserError $e) {
            $c->reply('⚠️ ' . Text::e($e->getMessage()));
            return;
        }
        $c->clearState();
        $c->reply('✅ «' . Text::e((string)$p['name']) . '» اضافه شد.', Kb::inline([
            [Kb::btn('➕ افزودن', 'e:go:add:' . $p['id']), Kb::btn('➖ کسر', 'e:go:sub:' . $p['id'])],
            [Kb::btn('👤 کارت شخص', 'p:v:' . $p['id']), Kb::btn('🏠 منو', 'm:home')],
        ]));
    }

    // ---- rename / delete ---------------------------------------------------------------------

    public function askRename(Ctx $c, array $a): void
    {
        $p = $this->contacts()->find($c->userId, (int)($a[0] ?? 0));
        if ($p === null) {
            $c->answer('پیدا نشد', true);
            return;
        }
        $c->answer();
        $c->setState('p_ren', ['id' => (int)$p['id']]);
        $c->ask('✏️ اسم جدید برای <b>' . Text::e((string)$p['name']) . '</b> را بنویس:');
    }

    /** @param array<string,mixed> $data */
    public function onRename(Ctx $c, array $data): void
    {
        try {
            $this->contacts()->rename($c->userId, (int)$data['id'], (string)$c->text);
        } catch (UserError $e) {
            $c->reply('⚠️ ' . Text::e($e->getMessage()));
            return;
        }
        $c->clearState();
        $this->card($c, (int)$data['id']);
    }

    public function confirmDelete(Ctx $c, array $a): void
    {
        $p = $this->contacts()->find($c->userId, (int)($a[0] ?? 0));
        if ($p === null) {
            $c->answer('پیدا نشد', true);
            return;
        }
        $bal = $this->ledger()->balance((int)$p['id']);
        $warn = $bal !== 0 ? "\n⚠️ مانده‌اش صفر نیست: " . View::short($bal) : '';
        $c->edit(
            '🗑 «' . Text::e((string)$p['name']) . '» از لیست حذف شود؟' . $warn . "\n<i>تاریخچه نگه داشته می‌شود ولی شخص دیگر دیده نمی‌شود.</i>",
            Kb::inline([[Kb::btn('✅ بله، حذف', 'p:delok:' . $p['id']), Kb::btn('✖️ نه', 'p:v:' . $p['id'])]])
        );
    }

    public function delete(Ctx $c, array $a): void
    {
        $this->contacts()->archive($c->userId, (int)($a[0] ?? 0));
        $c->answer('حذف شد');
        $this->listView($c, 0);
    }

    // ---- link / notify -----------------------------------------------------------------------

    public function invite(Ctx $c, array $a): void
    {
        $id = (int)($a[0] ?? 0);
        try {
            $token = $this->links()->createInvite($c->userId, $id);
        } catch (UserError $e) {
            $c->answer($e->getMessage(), true);
            return;
        }
        $p = $this->contacts()->find($c->userId, $id);
        $link = $this->bot()->link('i_' . $token);
        $c->answer();
        $c->edit(
            '🔗 <b>لینک دعوت برای ' . Text::e((string)$p['name']) . "</b>\n\n"
            . ($p['contact_type'] === 'organization' ? 'این لینک برای یک عضو است؛ برای هر نفر جداگانه لینک بساز. ' : 'این لینک را فقط برای خودش بفرست. ')
            . "(۷ روز اعتبار، یک‌بار مصرف):\n" . $link . "\n\n"
            . "بعد از قبول کردن او:\n• مانده و تراکنش‌های همین یک حساب را می‌بیند\n• می‌تواند «پرداخت کردم» اعلام کند؛ فقط با تایید تو ثبت می‌شود\n• به بقیه حساب‌های تو و ویرایش حساب دسترسی ندارد",
            Kb::inline([[Kb::btn('🔙 کارت شخص', 'p:v:' . $id)]])
        );
    }

    public function unlink(Ctx $c, array $a): void
    {
        $this->contacts()->unlinkByOwner($c->userId, (int)($a[0] ?? 0));
        $c->answer('اتصال قطع شد');
        $this->card($c, (int)($a[0] ?? 0));
    }

    public function toggleNotify(Ctx $c, array $a): void
    {
        $p = $this->contacts()->find($c->userId, (int)($a[0] ?? 0));
        if ($p === null) {
            $c->answer('پیدا نشد', true);
            return;
        }
        $this->contacts()->setNotify($c->userId, (int)$p['id'], !$p['notify']);
        $c->answer($p['notify'] ? 'اعلان خاموش شد' : 'اعلان روشن شد');
        $this->card($c, (int)$p['id']);
    }
}

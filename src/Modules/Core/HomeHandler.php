<?php
declare(strict_types=1);

namespace App\Modules\Core;

use App\Core\Router;
use App\Telegram\Ctx;
use App\Telegram\Kb;
use App\Support\View;

/** /start, /menu, /help, /cancel, summary. */
final class HomeHandler extends BaseHandler
{
    public function register(Router $r): void
    {
        $r->command(['start', 'menu'], [$this, 'start']);
        $r->command('help', fn(Ctx $c) => $this->help($c));
        $r->command('cancel', [$this, 'cancel']);
        $r->command(['app', 'panel'], [$this, 'app']);
        $r->command(['summary', 'sum'], fn(Ctx $c) => $this->summary($c));
        $r->callback('m:home', fn(Ctx $c) => $this->home($c));
        $r->callback('m:help', fn(Ctx $c) => $this->help($c));
        $r->callback('m:cancel', [$this, 'cancel']);
        $r->callback('m:sum', fn(Ctx $c) => $this->summary($c));
        $r->callback('m:noop', fn(Ctx $c) => $c->answer());
        $r->callback('m:skipgroup', function (Ctx $c): void {
            $this->users()->setOnboarded($c->userId);
            $this->home($c);
        });
        $r->fallback(fn(Ctx $c) => $c->reply("نفهمیدم 🤔 /start را بزن تا منو بیاید، یا /help برای راهنما."));
    }

    public function start(Ctx $c): void
    {
        if ($c->isGroup) {
            if (!$this->bindings()->has($c->userId, $c->chatId, $c->threadId)) {
                $c->reply("برای فعال‌کردن ربات روی حساب خودت، داخل همین تاپیک بنویس:\n/setgroup");
                return;
            }
            $this->home($c);
            return;
        }
        if (!$this->users()->find($c->userId)['onboarded'] && $this->bindings()->forUser($c->userId) === []) {
            $this->onboard($c);
            return;
        }
        $this->home($c);
    }

    private function onboard(Ctx $c): void
    {
        $c->reply(
            "👋 سلام <b>" . \App\Support\Text::e($c->displayName()) . "</b>!\n"
            . "من دفتر حساب‌کتاب شخصی‌ات هستم.\n\n"
            . "🏠 <b>اول گروهت را معرفی کن:</b>\n"
            . "۱) با دکمه‌ی زیر من را به گروه خصوصی‌ات اضافه کن\n"
            . "۲) داخل تاپیک «مالی» بنویس <code>/setgroup</code>\n\n"
            . "از این به بعد همان‌جا هم می‌توانی حساب‌ها را ثبت کنی. اگر نمی‌خواهی گروه داشته باشی، پیوی هم کامل کار می‌کند.",
            Kb::inline([
                [Kb::url('➕ افزودن ربات به گروه', $this->bot()->groupLink())],
                [Kb::btn('👤 ثبت مشخصات شخصی (اختیاری)', 'm:profile')],
                [Kb::btn('📱 فعلاً فقط پیوی', 'm:skipgroup')],
            ])
        );
    }

    public function app(Ctx $c): void
    {
        $btn = $this->menu()->appButton($c->isPrivate);
        if ($btn === null) {
            $c->reply($c->isPrivate
                ? 'مینی‌اپ هنوز فعال نشده است (WEBAPP_URL در .env تنظیم نشده).'
                : 'مینی‌اپ را در پیوی ربات باز کن: /app');
            return;
        }
        $c->reply('📱 دفتر حساب با ظاهر کامل: ثبت سریع، صورت‌حساب، تاییدیه‌ها و حساب‌های مشترک.', Kb::inline([[$btn]]));
    }

    public function home(Ctx $c): void
    {
        $this->users()->setOnboarded($c->userId);
        $c->edit(
            $this->menu()->homeText($c->userId, $c->displayName()),
            $this->menu()->homeKeyboard($c->userId, $c->isPrivate)
        );
    }

    public function cancel(Ctx $c): void
    {
        $c->clearState();
        $c->answer('انصراف داده شد');
        $c->edit('✖️ انصراف داده شد.', Kb::inline([[Kb::btn('🏠 منو', 'm:home')]]));
    }

    public function summary(Ctx $c): void
    {
        $s = $this->ledger()->summary($c->userId);
        if ($s['people'] === []) {
            $c->edit('هنوز کسی در دفترت نیست.', Kb::inline([[Kb::btn('🆕 شخص جدید', 'p:new'), Kb::btn('🏠 منو', 'm:home')]]));
            return;
        }
        $lines = [];
        foreach ($s['people'] as $p) {
            $b = (int)$p['balance'];
            $icon = $b > 0 ? '🟢' : ($b < 0 ? '🔴' : '⚪️');
            $lines[] = $icon . ' ' . \App\Support\Text::e((string)$p['name']) . ' — ' . View::short($b);
        }
        $t = "📊 <b>خلاصه حساب‌ها</b>\n\n" . implode("\n", $lines)
            . "\n\n🟢 جمع طلب: <b>" . View::amount($s['receivable']) . '</b>'
            . "\n🔴 جمع بدهی: <b>" . View::amount($s['payable']) . '</b>'
            . "\n⚖️ خالص: <b>" . ($s['net'] >= 0 ? 'طلب ' : 'بدهی ') . View::amount(abs($s['net'])) . '</b>';
        $c->edit($t, Kb::inline([[Kb::btn('📤 اکسل', 'x:0'), Kb::btn('🏠 منو', 'm:home')]]));
    }

    public function help(Ctx $c): void
    {
        $t = <<<'TXT'
📖 <b>راهنما</b>

<b>👥 افراد</b>
/person — لیست افراد
<code>/person add علی</code> — شخص جدید
<code>/person علی</code> — کارت شخص
<code>/person rename علی | علی رضا</code>
<code>/person del علی</code>

<b>➕➖ ثبت</b>
<code>/add علی 2 میلیون بابت ناهار</code> — به طلبت اضافه می‌شود
<code>/sub علی 500 هزار بابت قبض</code> — کم می‌شود
مبلغ: <code>2m</code> · <code>500k</code> · <code>۲ میلیون و ۵۰۰ هزار</code> · <code>2,500,000</code>
فقط <code>/add</code> یا <code>/sub</code> بزن تا با دکمه ادامه بدهیم.
بعد از هر ثبت، جمع نهایی شخص نشان داده می‌شود.

<b>📒 گزارش</b>
<code>/statement علی</code> — صورت‌حساب
/summary — خلاصه همه
<code>/balance علی</code> — مانده
<code>/export علی</code> — اکسل (بدون نام = همه)
/undo — لغو آخرین تراکنش
/settle نام — تسویه (وقتی مانده صفر است) با عنوان

<b>🤝 اشتراک با دوست</b>
در کارت شخص «🔗 لینک دعوت» را بزن و برای دوستت بفرست. او حسابش را می‌بیند و با /paid اعلام پرداخت می‌کند؛ بعد از تایید تو ثبت می‌شود. او به بقیه حساب‌های تو دسترسی ندارد.
/pending — درخواست‌های منتظر تایید
/myaccounts — حساب‌های من نزد دیگران

<b>👤 مشخصات شخصی</b>
/profile — ثبت یا ویرایش نام کامل، شماره تلفن و نشانی؛ تلفن و نشانی فقط روی فاکتورها نمایش داده می‌شوند.

<b>🏠 گروه</b>
/setgroup — (داخل گروه/تاپیک) فعال‌سازی برای حساب خودت
/ungroup — غیرفعال‌سازی
نکته: برای ادامه‌ی مرحله‌ها در گروه، روی پیام ربات ریپلای کن.
TXT;
        $c->edit($t, Kb::inline([[Kb::btn('🏠 منو', 'm:home')]]));
    }
}

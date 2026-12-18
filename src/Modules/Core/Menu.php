<?php
declare(strict_types=1);

namespace App\Modules\Core;

use App\Core\Config;
use App\Repo\ClaimRepo;
use App\Repo\ContactRepo;
use App\Service\BotInfo;
use App\Service\LedgerService;
use App\Support\Money;
use App\Support\Text;
use App\Support\View;
use App\Telegram\Kb;

/** Home screen text + keyboard (shared by /start, /menu and the group activation message). */
final class Menu
{
    public function __construct(
        private LedgerService $ledger,
        private ClaimRepo $claims,
        private ContactRepo $contacts,
        private Config $config,
        private BotInfo $bot
    ) {
    }

    /**
     * Mini-app entry. Inline `web_app` buttons only work in private chats; in groups we can only offer a
     * direct link, and only when WEBAPP_SHORTNAME (BotFather /newapp) is configured.
     */
    public function appButton(bool $private): ?array
    {
        $url = $this->config->get('WEBAPP_URL');
        if ($url === null) {
            return null;
        }
        if ($private) {
            return ['text' => '📱 باز کردن مینی‌اپ', 'web_app' => ['url' => $url]];
        }
        $short = $this->config->get('WEBAPP_SHORTNAME');
        return $short ? Kb::url('📱 مینی‌اپ', 'https://t.me/' . $this->bot->username() . '/' . $short) : null;
    }

    public function homeText(int $userId, string $name): string
    {
        $s = $this->ledger->summary($userId);
        $t = '👋 سلام <b>' . Text::e($name) . "</b>\nدفتر حساب‌کتاب شخصی تو آماده است.\n";
        if ($s['people'] !== []) {
            $t .= "\n📊 <b>وضعیت کلی</b> (" . Money::format(count($s['people'])) . " نفر)\n"
                . '• طلب تو: <b>' . View::amount($s['receivable']) . "</b>\n"
                . '• بدهی تو: <b>' . View::amount($s['payable']) . "</b>\n";
        } else {
            $t .= "\nهنوز کسی را اضافه نکردی؛ با «➕ شخص جدید» شروع کن.\n";
        }
        return $t;
    }

    public function homeKeyboard(int $userId, bool $private = true): array
    {
        $pending = $this->claims->pendingCount($userId);
        $shared = count($this->contacts->sharedFor($userId));
        $rows = [];
        if ($app = $this->appButton($private)) {
            $rows[] = [$app];
        }
        $rows = array_merge($rows, [
            [Kb::btn('➕ افزودن به حساب', 'e:pick:add'), Kb::btn('➖ کسر از حساب', 'e:pick:sub')],
            [Kb::btn('👥 افراد', 'p:list:0'), Kb::btn('🆕 شخص جدید', 'p:new')],
            [Kb::btn('📒 صورت‌حساب', 's:pick'), Kb::btn('📊 خلاصه', 'm:sum')],
            [Kb::btn('📤 اکسل', 'x:pick'), Kb::btn('↩️ لغو آخرین', 't:last')],
            [Kb::btn('📅 اقساط', 'i:list')],
        ]);
        $extra = [];
        if ($pending > 0) {
            $extra[] = Kb::btn("🔔 تاییدیه‌ها ({$pending})", 'c:list');
        }
        if ($shared > 0) {
            $extra[] = Kb::btn("🤝 حساب من نزد دیگران ({$shared})", 'f:list');
        }
        if ($extra) {
            $rows[] = $extra;
        }
        if ($private) {
            $rows[] = [Kb::btn('👤 مشخصات شخصی', 'm:profile')];
        }
        $rows[] = [Kb::btn('🏠 گروه‌ها', 'g:list'), Kb::btn('❓ راهنما', 'm:help')];
        return Kb::inline($rows);
    }
}

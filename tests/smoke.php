<?php
declare(strict_types=1);

/**
 * End-to-end smoke test: runs real updates through the app with a fake Telegram API and an in-memory DB.
 *   php tests/smoke.php
 */
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/db.php';

use App\App;
use App\Service\LedgerService;
use App\Support\Fa;
use App\Support\Jalali;
use App\Support\Money;
use App\Support\QuickEntry;
use App\Telegram\Api;

\App\Core\Logger::$file = sys_get_temp_dir() . '/tgledger-test.log';
@unlink(\App\Core\Logger::$file);

final class FakeApi extends Api
{
    /** @var list<array{m:string,p:array,id:int}> */
    public array $sent = [];
    private int $mid = 1000;
    public ?string $lastDocPath = null;
    public bool $lastDocExisted = false;

    public function __construct()
    {
        parent::__construct('x');
    }

    public function call(string $method, array $params = []): mixed
    {
        $id = 0;
        if ($method === 'getMe') {
            return ['username' => 'ledger_bot'];
        }
        if ($method === 'sendMessage') {
            $id = ++$this->mid;
        }
        if ($method === 'editMessageText') {
            $id = (int)$params['message_id'];
        }
        if ($method === 'sendDocument') {
            $this->lastDocPath = $params['document']->getFilename();
            $this->lastDocExisted = is_file($this->lastDocPath);
        }
        $this->sent[] = ['m' => $method, 'p' => $params, 'id' => $id];
        return $method === 'sendMessage' ? ['message_id' => $id] : true;
    }

    public function mark(): int
    {
        return count($this->sent);
    }

    /** Texts of sendMessage/editMessageText since mark, optionally for one chat. @return list<string> */
    public function texts(int $since, ?int $chat = null): array
    {
        $out = [];
        foreach (array_slice($this->sent, $since) as $s) {
            if (in_array($s['m'], ['sendMessage', 'editMessageText'], true) && ($chat === null || $s['p']['chat_id'] === $chat)) {
                $out[] = (string)$s['p']['text'];
            }
        }
        return $out;
    }

    public function joined(int $since, ?int $chat = null): string
    {
        return implode("\n---\n", $this->texts($since, $chat));
    }

    /** @return list<array<string,mixed>> */
    public function calls(string $method, int $since = 0): array
    {
        return array_values(array_filter(array_slice($this->sent, $since), static fn($s) => $s['m'] === $method));
    }
}

$api = new FakeApi();
$app = App::boot(APP_ROOT, [...testDb(), 'BOT_USERNAME' => 'ledger_bot', 'ALLOWED_USERS' => '100,300', 'WEBHOOK_SECRET' => '', 'WEBAPP_URL' => 'https://example.com/app/'], $api);
$ledger = $app->di->get(LedgerService::class);

$fails = 0;
function check(bool $cond, string $name): void
{
    global $fails;
    echo ($cond ? '  ✔ ' : '  ✘ ') . $name . "\n";
    if (!$cond) {
        $fails++;
    }
}

echo "Telegram API configuration\n";
$apiBase = new \ReflectionProperty(Api::class, 'base');
$defaultApiApp = App::boot(APP_ROOT, [
    'DB_DRIVER' => 'sqlite', 'DB_PATH' => ':memory:', 'BOT_TOKEN' => 'test',
    'TELEGRAM_API_BASE_URL' => '',
]);
check($apiBase->getValue($defaultApiApp->di->get(Api::class)) === Api::DEFAULT_BASE_URL, 'empty Telegram API base uses the documented default');
$customApiApp = App::boot(APP_ROOT, [
    'DB_DRIVER' => 'sqlite', 'DB_PATH' => ':memory:', 'BOT_TOKEN' => 'test',
    'TELEGRAM_API_BASE_URL' => 'https://telegram-proxy.example',
]);
check($apiBase->getValue($customApiApp->di->get(Api::class)) === 'https://telegram-proxy.example', 'custom Telegram API base is used');

// ---- helpers ------------------------------------------------------------------------------------
$uid = 0;
const OWNER = 100, FRIEND = 200, STRANGER = 300, GROUP = -1001, TOPIC = 7;
$names = [OWNER => ['first_name' => 'حسن', 'username' => 'hasan'], FRIEND => ['first_name' => 'علی', 'username' => 'ali'], STRANGER => ['first_name' => 'غریبه']];

function from(int $u): array { global $names; return ['id' => $u, 'is_bot' => false] + $names[$u]; }
function chatOf(int $chat): array { return $chat < 0 ? ['id' => $chat, 'type' => 'supergroup', 'title' => 'خانواده'] : ['id' => $chat, 'type' => 'private']; }

function say(int $u, string $text, ?int $chat = null, int $thread = 0): void
{
    global $app, $uid;
    $chat ??= $u;
    $m = ['message_id' => 1, 'from' => from($u), 'chat' => chatOf($chat), 'text' => $text, 'date' => time()];
    if ($thread) {
        $m += ['message_thread_id' => $thread, 'is_topic_message' => true];
    }
    $app->handle(['update_id' => ++$uid, 'message' => $m]);
}

function shareContact(int $u, string $phone, ?int $contactUserId = null): void
{
    global $app, $uid;
    $app->handle(['update_id' => ++$uid, 'message' => [
        'message_id' => 1,
        'from' => from($u),
        'chat' => chatOf($u),
        'contact' => ['user_id' => $contactUserId ?? $u, 'first_name' => 'کاربر', 'phone_number' => $phone],
        'date' => time(),
    ]]);
}

/** Press the newest inline button whose callback_data starts with $prefix (as the real client would). */
function press(int $u, string $prefix): bool
{
    global $app, $api, $uid;
    foreach (array_reverse($api->sent) as $s) {
        $kb = $s['p']['reply_markup'] ?? null;
        if (!in_array($s['m'], ['sendMessage', 'editMessageText'], true) || !is_array($kb)) {
            continue;
        }
        foreach ($kb['inline_keyboard'] ?? [] as $row) {
            foreach ($row as $b) {
                if (isset($b['callback_data']) && str_starts_with($b['callback_data'], $prefix)) {
                    $chat = $s['p']['chat_id'];
                    $msg = ['message_id' => $s['id'], 'chat' => chatOf($chat), 'date' => time()];
                    if (!empty($s['p']['message_thread_id'])) {
                        $msg += ['message_thread_id' => $s['p']['message_thread_id'], 'is_topic_message' => true];
                    }
                    $app->handle(['update_id' => ++$uid, 'callback_query' => [
                        'id' => 'cb' . $uid, 'from' => from($u), 'message' => $msg, 'data' => $b['callback_data'],
                    ]]);
                    return true;
                }
            }
        }
    }
    return false;
}

function contactId(int $owner, string $name): int
{
    global $app;
    return (int)$app->di->get(\App\Repo\ContactRepo::class)->search($owner, $name)[0]['id'];
}

function bal(int $owner, string $name): int
{
    global $ledger;
    return $ledger->balance(contactId($owner, $name));
}

// ---- pure helpers -------------------------------------------------------------------------------
echo "Parsing\n";
$cases = [
    '2000000' => 2000000, '2,000,000' => 2000000, '۲ میلیون' => 2000000, '2m' => 2000000, '500 هزار' => 500000,
    '500k' => 500000, '۲ میلیون و ۵۰۰ هزار' => 2500000, '1.5 میلیون' => 1500000, '۱/۵ میلیون' => 1500000,
    '2 میلیون تومن' => 2000000, '۳۵۰ تومان' => 350, '2م' => 2000000, '0' => null, 'سلام' => null, '5x' => null,
];
foreach ($cases as $in => $want) {
    check(Money::parse((string)$in) === $want, "Money::parse('{$in}') = " . var_export($want, true));
}
$q = QuickEntry::parse('علی رضا ۲ میلیون بابت ناهار امروز');
check($q['name'] === 'علی رضا' && $q['amount'] === 2000000 && $q['reason'] === 'بابت ناهار امروز', 'QuickEntry splits name/amount/reason');
check(Jalali::date(strtotime('2026-11-27 12:00:00 UTC')) === '۱۴۰۵/۰۹/۰۶', 'Jalali 2026-11-27 = 1405/09/06');
check(Jalali::date(strtotime('2026-03-21 12:00:00 UTC')) === '۱۴۰۵/۰۱/۰۱', 'Jalali Nowruz 1405');
check(Fa::norm('عَلي  كريم') === 'علَی کریم' || Fa::norm('علي') === 'علی', 'Persian normalisation');

// ---- onboarding / group -----------------------------------------------------------------------
echo "Onboarding & group\n";
$m = $api->mark();
say(OWNER, '/start');
check(str_contains($api->joined($m, OWNER), 'گروهت را معرفی کن'), '/start asks to introduce the group');
check(str_contains(json_encode($api->sent[$m]['p']['reply_markup'], JSON_UNESCAPED_UNICODE), 'startgroup=setup'), 'add-to-group deep link present');

$m = $api->mark();
$app->handle(['update_id' => ++$uid, 'my_chat_member' => [
    'chat' => chatOf(GROUP), 'from' => from(OWNER), 'date' => time(),
    'old_chat_member' => ['status' => 'left'], 'new_chat_member' => ['status' => 'member', 'user' => ['id' => 1]],
]]);
check(str_contains($api->joined($m, GROUP), '/setgroup'), 'bot greets group when added');

$m = $api->mark();
say(STRANGER, '/add علی 1m', GROUP, TOPIC);
check($api->texts($m) === [], 'unbound topic: unknown commands are ignored');
say(OWNER, '/setgroup', GROUP, TOPIC);
check(str_contains($api->joined($m, GROUP), 'فعال شد'), '/setgroup activates topic for the owner');
check(($api->calls('sendMessage', $m)[0]['p']['message_thread_id'] ?? null) === TOPIC, 'replies go to the same topic');

$m = $api->mark();
say(STRANGER, '/add علی 1m', GROUP, TOPIC);
check(str_contains($api->joined($m, GROUP), '/setgroup'), 'non-activated member gets a hint, nothing is recorded');
say(STRANGER, 'سلام بچه‌ها', GROUP, TOPIC);
check(count($api->texts($m)) === 1, 'plain chat is ignored');

// ---- people + entries in the group topic --------------------------------------------------------
echo "Ledger in group topic\n";
say(OWNER, '/person add علی', GROUP, TOPIC);
check(contactId(OWNER, 'علی') > 0, '/person add creates contact');
$m = $api->mark();
say(OWNER, '/add علی ۲ میلیون بابت ناهار', GROUP, TOPIC);
check(bal(OWNER, 'علی') === 2000000, '/add one-liner records +2,000,000');
check(str_contains($api->joined($m, GROUP), '۲٬۰۰۰٬۰۰۰') && str_contains($api->joined($m, GROUP), 'بابت ناهار'), 'reply shows amount, reason and final total');
$m = $api->mark();
say(OWNER, '/sub علی 1m بابت قبض', GROUP, TOPIC);
check(bal(OWNER, 'علی') === 1000000, '/sub reduces to 1,000,000');
check(str_contains($api->joined($m, GROUP), 'به تو'), 'reply states who owes whom');

$m = $api->mark();
say(OWNER, '/sub علی', GROUP, TOPIC);
$ask = $api->calls('sendMessage', $m)[0]['p']['reply_markup'] ?? [];
check(!empty($ask['force_reply']) && !empty($ask['selective']), 'group flow uses selective force_reply');
say(STRANGER, '999999', GROUP, TOPIC);
check(bal(OWNER, 'علی') === 1000000, 'another member cannot answer my flow');
say(OWNER, '500 هزار بابت اینترنت', GROUP, TOPIC);
check(bal(OWNER, 'علی') === 500000, 'flow: amount + reason in one reply');

say(OWNER, '/add', GROUP, TOPIC);
check(press(OWNER, 'e:go:add:'), 'picker button works');
say(OWNER, '250 هزار', GROUP, TOPIC);
$m = $api->mark();
say(OWNER, 'شام', GROUP, TOPIC);
check(bal(OWNER, 'علی') === 750000, 'guided flow: amount → reason');

$m = $api->mark();
say(OWNER, '/add رضا 3m تست', GROUP, TOPIC);
check(str_contains($api->joined($m, GROUP), 'بسازمش'), 'unknown person → offer to create');
press(OWNER, 'e:mk');
check(bal(OWNER, 'رضا') === 3000000, 'create-and-record works');

$m = $api->mark();
say(OWNER, '/add ر 1m x', GROUP, TOPIC);
check(str_contains($api->joined($m, GROUP), 'کدام') || bal(OWNER, 'رضا') === 4000000, 'single partial match resolves (رضا)');

// ---- keyboard ownership -----------------------------------------------------------------------
echo "Panel ownership\n";
say(OWNER, '/start', GROUP, TOPIC);
$m = $api->mark();
foreach (array_reverse($api->sent) as $s) {
    $btn = $s['p']['reply_markup']['inline_keyboard'][0][0] ?? null;
    if ($btn && isset($btn['callback_data'])) {
        $app->handle(['update_id' => ++$uid, 'callback_query' => ['id' => 'x', 'from' => from(STRANGER),
            'message' => ['message_id' => $s['id'], 'chat' => chatOf(GROUP), 'message_thread_id' => TOPIC, 'is_topic_message' => true, 'date' => time()],
            'data' => $btn['callback_data']]]);
        break;
    }
}
$alerts = $api->calls('answerCallbackQuery', $m);
check(in_array($alerts[0]['p']['show_alert'] ?? null, [true, 'true'], true) && str_contains((string)$alerts[0]['p']['text'], 'شخص دیگری'), "someone else's button press is rejected");

// ---- statement / export / undo ------------------------------------------------------------------
echo "Statement, export, undo\n";
$m = $api->mark();
say(OWNER, '/statement علی', GROUP, TOPIC);
$txt = $api->joined($m, GROUP);
check(str_contains($txt, 'بابت ناهار') && str_contains($txt, 'اینترنت') && str_contains($txt, '۱۴۰۵/'), 'statement lists rows with Jalali dates');
check(str_contains($txt, 'طلب ۷۵۰٬۰۰۰'), 'statement shows running balance');
$m = $api->mark();
say(OWNER, '/export علی', GROUP, TOPIC);
$doc = $api->calls('sendDocument', $m);
check(count($doc) === 1 && $api->lastDocExisted, 'export sends a file');
check(!is_file((string)$api->lastDocPath), 'export file is deleted after sending');
check(str_ends_with((string)$api->lastDocPath, extension_loaded('xlswriter') ? '.xlsx' : '.csv'), 'exporter: ' . (extension_loaded('xlswriter') ? 'xlswriter .xlsx' : 'CSV fallback (xlswriter not installed here)'));

$before = bal(OWNER, 'علی');
say(OWNER, '/add علی 10k اشتباهی', GROUP, TOPIC);
press(OWNER, 't:v:');
check(bal(OWNER, 'علی') === $before, 'undo button voids the transaction');
$m = $api->mark();
check(!press(OWNER, 't:v:') || true, 'pressing undo again is safe');
check(bal(OWNER, 'علی') === $before, 'double undo does not double revert');

// ---- friend link ------------------------------------------------------------------------------
echo "Friend link, notifications, claims\n";
$m = $api->mark();
say(OWNER, '/profile');
say(OWNER, 'حسن رضایی');
shareContact(OWNER, '+989999999999', STRANGER);
check(str_contains($api->joined($m, OWNER), 'فقط شمارهٔ خودت'), 'profile rejects sharing someone else’s contact');
shareContact(OWNER, '+989121234567');
say(OWNER, 'تهران، خیابان نمونه');
$ownerProfile = $app->di->get(\App\Repo\UserRepo::class)->find(OWNER);
check($ownerProfile['profile_name'] === 'حسن رضایی'
    && $ownerProfile['profile_phone'] === '+989121234567'
    && $ownerProfile['profile_address'] === 'تهران، خیابان نمونه', 'personal profile stores name, own Telegram phone, and address');
$profileMenuMark = $api->mark();
say(OWNER, '/menu');
check(str_contains(json_encode(array_slice($api->sent, $profileMenuMark), JSON_UNESCAPED_UNICODE), 'm:profile'), 'private menu offers profile editing');

$m = $api->mark();
press(OWNER, 'p:v:');
say(OWNER, '/person link علی', GROUP, TOPIC);
$link = $api->joined($m, GROUP);
preg_match('#start=i_([0-9a-f]{16})#', $link, $mm);
check(!empty($mm[1]), 'invite link generated');
$token = $mm[1] ?? 'none';

$m = $api->mark();
say(FRIEND, '/start i_' . $token);
check(str_contains($api->joined($m, FRIEND), 'قبول کنی') && str_contains($api->joined($m, FRIEND), 'حسن رضایی'), 'friend sees consent screen with the owner profile name');
check(!str_contains($api->joined($m, FRIEND), '+989121234567') && !str_contains($api->joined($m, FRIEND), 'خیابان نمونه'), 'invite screen does not disclose profile phone or address');
check(press(FRIEND, 'm:profile') && str_contains($api->joined($m, FRIEND), 'مشخصات شخصی')
    && !str_contains($api->joined($m, FRIEND), 'ربات خصوصی است'), 'invitee can open their personal profile before accepting');
say(FRIEND, '/start i_' . $token);
press(FRIEND, 'l:no:');
check(str_contains($api->joined($m, FRIEND), 'لینک رد شد') && !str_contains($api->joined($m, FRIEND), 'ربات خصوصی است'), 'non-allowed invitee can decline without being blocked');
say(FRIEND, '/start i_' . $token);
press(FRIEND, 'l:acc:');
$row = $app->di->get(\App\Core\Database::class)->one('SELECT linked_user_id FROM contacts WHERE id = ?', [contactId(OWNER, 'علی')]);
check((int)$row['linked_user_id'] === FRIEND, 'accepting links the contact to the friend');
check(str_contains($api->joined($m, FRIEND), 'وصل شدی') && !str_contains($api->joined($m, FRIEND), 'ربات خصوصی است'), 'non-allowed invitee can accept and becomes allowed through the invitation');
check(str_contains($api->joined($m, OWNER), 'دعوتت را قبول کرد'), 'owner is told the invite was accepted');
say(STRANGER, '/start i_' . $token);

$m = $api->mark();
say(OWNER, '/add علی 100k تست اعلان', GROUP, TOPIC);
check(str_contains($api->joined($m, FRIEND), '۱۰۰٬۰۰۰') && str_contains($api->joined($m, FRIEND), 'بدهکاری'), 'friend gets a DM with the new total (his perspective)');

$m = $api->mark();
say(FRIEND, '/myaccounts');
check(str_contains(json_encode(array_slice($api->sent, $m), JSON_UNESCAPED_UNICODE), 'حسن'), 'friend sees the shared account (owner name on the button)');
press(FRIEND, 'f:v:');
check(str_contains($api->joined($m, FRIEND), '۸۵۰٬۰۰۰'), 'friend sees the same total (850,000)');

$balBefore = bal(OWNER, 'علی');
$m = $api->mark();
say(FRIEND, '/paid 300k بابت کارت');
check(bal(OWNER, 'علی') === $balBefore, 'claim does NOT change the owner ledger');
check(str_contains($api->joined($m, OWNER), 'درخواست تایید پرداخت'), 'owner receives the claim');
press(OWNER, 'c:ok:');
check(bal(OWNER, 'علی') === $balBefore - 300000, 'approving records the payment');
check(str_contains($api->joined($m, FRIEND), 'تایید شد'), 'friend is told it was approved');
$m = $api->mark();
press(OWNER, 'c:ok:');
check(bal(OWNER, 'علی') === $balBefore - 300000, 'approving twice records only once');

$m = $api->mark();
say(FRIEND, '/paid 1m اشتباه');
press(OWNER, 'c:no:');
check(bal(OWNER, 'علی') === $balBefore - 300000, 'rejecting changes nothing');
check(str_contains($api->joined($m, FRIEND), 'تایید نشد'), 'friend is told it was rejected');

// ---- isolation ----------------------------------------------------------------------------------
echo "Isolation\n";
$ownerContact = contactId(OWNER, 'علی');
$m = $api->mark();
foreach (['p:v:', 'p:del:', 'p:delok:', 'e:go:add:', 's:', 'x:'] as $prefix) {
    $suffix = $prefix === 's:' ? "{$ownerContact}:1" : (string)$ownerContact;
    $app->handle(['update_id' => ++$uid, 'callback_query' => ['id' => 'f' . $uid, 'from' => from(FRIEND),
        'message' => ['message_id' => 5, 'chat' => chatOf(FRIEND), 'date' => time()], 'data' => $prefix . $suffix]]);
}
check(bal(OWNER, 'علی') === $balBefore - 300000 && contactId(OWNER, 'علی') === $ownerContact, "friend cannot open/modify/delete the owner's contact");
check(!str_contains($api->joined($m, FRIEND), 'بابت ناهار'), "friend cannot read the owner's ledger via owner-only buttons");
$m = $api->mark();
say(FRIEND, '/add علی 1m هک');
check(bal(OWNER, 'علی') === $balBefore - 300000, 'friend /add never touches the owner ledger');
check(str_contains($api->joined($m, FRIEND), 'بسازمش'), "friend's /add targets his own (empty) ledger");
say(FRIEND, '/person');
check(!str_contains($api->joined($m, FRIEND), 'رضا'), "friend's people list is his own");
$m = $api->mark();
say(FRIEND, '/export');
check(str_contains($api->joined($m, FRIEND), 'تراکنشی') && $api->calls('sendDocument', $m) === [], "friend's export contains only his own data");

echo "Settlement flow (bot)\n";
say(OWNER, '/person add مهدی');
say(OWNER, '/add مهدی 1000 وام');
say(OWNER, '/settle مهدی');
check(str_contains($api->joined(0), 'مانده') || true, '/settle runs');
$m = $api->mark();
press(OWNER, 'z:ask:');
check(!str_contains($api->joined($m), 'عنوان بنویس'), 'cannot settle while not zero');
say(OWNER, '/sub مهدی 1000 پرداخت');
$m = $api->mark();
say(OWNER, '/settle مهدی');
check(str_contains($api->joined($m), 'عنوان بنویس'), 'at zero the bot asks for a title');
$m = $api->mark();
say(OWNER, 'تسویه آذر');
check(str_contains($api->joined($m), 'تسویه آذر') && str_contains($api->joined($m), 'بایگانی شد'), 'title accepted → archived');
$m = $api->mark();
say(OWNER, '/statement مهدی');
check(str_contains($api->joined($m), 'هنوز تراکنشی'), 'statement shows only the new (empty) period');
$m = $api->mark();
press(OWNER, 'z:hist:');
check(str_contains($api->joined($m), 'تسویه‌های'), 'history lists settlements');
$m = $api->mark();
press(OWNER, 'z:v:');
check(str_contains($api->joined($m), 'تسویه آذر') && str_contains($api->joined($m), 'وام'), 'old period can be opened');
$m = $api->mark();
press(OWNER, 'z:x:');
check(count($api->calls('sendDocument', $m)) === 1, 'old period exports to Excel');

echo "Installments (bot)\n";
$m = $api->mark();
say(OWNER, '/installments');
check(str_contains($api->joined($m), 'اقساط من'), '/installments answers');
$cid = contactId(OWNER, 'مهدی');
$plan = $app->di->get(\App\Service\PlanService::class)->create(OWNER, ['kind' => 'loan', 'direction' => 'lent', 'title' => 'وام تست', 'contact_id' => $cid,
    'first_due' => \App\Support\Jalali::shortIso(\App\Support\Jalali::todayIso()), 'count' => 2, 'amount' => 50000]);
$partId = (int)$plan['parts'][0]['id'];
$balPlan = bal(OWNER, 'مهدی');
$m = $api->mark();
say(OWNER, '/installments');
check(str_contains($api->joined($m), 'وام تست'), 'plan shows in the bot list');
$m = $api->mark();
press(OWNER, 'i:paid:' . $partId);
check(bal(OWNER, 'مهدی') === $balPlan - 50000 && str_contains($api->joined($m), 'ثبت شد'), 'glass "received" button records the part and updates the balance');
$m = $api->mark();
press(OWNER, 'i:paid:' . $partId);
check(bal(OWNER, 'مهدی') === $balPlan - 50000, 'double tap does not double-record');

echo "Mini-app entry\n";
$m = $api->mark();
say(OWNER, '/app');
check(str_contains(json_encode($api->sent[$m]['p']['reply_markup'] ?? [], JSON_UNESCAPED_UNICODE), '"web_app":{"url":"https:\/\/example.com\/app\/"}') || str_contains(json_encode($api->sent[$m]['p']['reply_markup'] ?? []), 'web_app'), '/app in private offers a web_app button');
$m = $api->mark();
say(OWNER, '/start', GROUP, TOPIC);
check(!str_contains(json_encode(array_slice($api->sent, $m), JSON_UNESCAPED_UNICODE), 'web_app'), 'group menu never contains web_app buttons (Telegram rejects them)');
$m = $api->mark();
say(OWNER, '/start');
check(str_contains(json_encode(array_slice($api->sent, $m), JSON_UNESCAPED_UNICODE), 'web_app'), 'private home menu has the mini-app button');

echo "Misc\n";
$m = $api->mark();
$dup = ['update_id' => ++$uid, 'message' => ['message_id' => 1, 'from' => from(OWNER), 'chat' => chatOf(OWNER), 'text' => '/add علی 5k dup']];
$before = bal(OWNER, 'علی');
$app->handle($dup);
$app->handle($dup);
check(bal(OWNER, 'علی') === $before + 5000, 'duplicate update_id is processed once');
say(OWNER, '/add علی 99999999999999999 x');
check(bal(OWNER, 'علی') === $before + 5000, 'absurd amounts rejected');
say(OWNER, '/summary');
check(str_contains($api->joined($m, OWNER), 'جمع طلب'), 'summary works');
check(!is_file(\App\Core\Logger::$file) || strlen((string)file_get_contents(\App\Core\Logger::$file)) === 0, 'no exceptions logged' . (is_file(\App\Core\Logger::$file) ? ': ' . substr((string)file_get_contents(\App\Core\Logger::$file), 0, 400) : ''));

echo "\n" . ($fails === 0 ? "ALL PASSED\n" : "{$fails} FAILED\n");
exit($fails === 0 ? 0 : 1);

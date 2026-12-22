<?php
declare(strict_types=1);

/** Mini-app API tests with real (signed) Telegram initData.   php tests/api.php */
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/db.php';

use App\Api\InitData;
use App\App;
use App\Telegram\Api;

\App\Core\Logger::$file = sys_get_temp_dir() . '/tgledger-api-test.log';
@unlink(\App\Core\Logger::$file);

final class ApiFake extends Api
{
    public array $sent = [];
    public array $documents = [];
    public bool $docExisted = false;
    public ?string $docPath = null;

    public function __construct() { parent::__construct('x'); }

    public function call(string $method, array $params = []): mixed
    {
        if ($method === 'getMe') {
            return ['username' => 'ledger_bot'];
        }
        if ($method === 'sendDocument') {
            $this->docPath = $params['document']->getFilename();
            $this->docExisted = is_file($this->docPath);
            $contents = $this->docExisted ? file_get_contents($this->docPath) : false;
            $this->documents[] = [
                'chat_id' => (int)$params['chat_id'],
                'pdf' => is_string($contents) && str_starts_with($contents, '%PDF-'),
                'filename' => $params['document']->getPostFilename(),
                'path' => $this->docPath,
            ];
        }
        $this->sent[] = [$method, $params];
        return ['message_id' => 1];
    }
}

const TOKEN = '123456:TEST-TOKEN';
$tg = new ApiFake();
$app = App::boot(APP_ROOT, [...testDb(), 'BOT_TOKEN' => TOKEN, 'BOT_USERNAME' => 'ledger_bot', 'ALLOWED_USERS' => '', 'API_DEV_TOKEN' => ''], $tg);
$kernel = $app->api();

$fails = 0;
function check(bool $c, string $n): void { global $fails; echo ($c ? '  ✔ ' : '  ✘ ') . $n . "\n"; $fails += $c ? 0 : 1; }

function initData(int $uid, string $name = 'کاربر', ?int $authDate = null): string
{
    return InitData::sign([
        'auth_date' => (string)($authDate ?? time()), 'query_id' => 'AAH', 'signature' => 'sig',
        'user' => ['id' => $uid, 'first_name' => $name, 'username' => 'u' . $uid],
    ], TOKEN);
}

/** @param array<string,string|int> $fields @return array<string,string|int> */
function telegramWidgetData(array $fields, string $token = TOKEN): array
{
    ksort($fields, SORT_STRING);
    $lines = [];
    foreach ($fields as $key => $value) {
        $lines[] = $key . '=' . $value;
    }
    $fields['hash'] = hash_hmac('sha256', implode("\n", $lines), hash('sha256', $token, true));
    return $fields;
}

/** @return array{0:int,1:array} */
function req(?int $uid, string $method, string $path, ?array $body = null, array $query = [], ?string $rawInit = null): array
{
    global $kernel;
    $h = [];
    if ($rawInit !== null) {
        $h['X-Init-Data'] = $rawInit;
    } elseif ($uid !== null) {
        $h['X-Init-Data'] = initData($uid);
    }
    $r = $kernel->handle($method, $path, $h, $query, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE));
    return [$r->status, json_decode($r->json(), true) ?? []];
}

const A = 1001, B = 1002, C = 1003;

echo "Auth\n";
check(req(null, 'GET', '/me')[0] === 401, 'no initData → 401');
$forged = initData(A) . 'x';
check(req(null, 'GET', '/me', null, [], $forged)[0] === 401, 'tampered hash → 401');
$other = InitData::sign(['auth_date' => (string)time(), 'user' => ['id' => A, 'first_name' => 'x']], 'other:token');
check(req(null, 'GET', '/me', null, [], $other)[0] === 401, 'signed with another bot token → 401');
check(req(null, 'GET', '/me', null, [], initData(A, 'x', time() - 90000))[0] === 401, 'expired initData → 401');
check(req(A, 'GET', '/me')[0] === 200, 'valid initData → 200');
$tinyPng = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jA3sAAAAASUVORK5CYII=';
[$s, $r] = req(A, 'GET', '/issuer-profile');
check($s === 200 && $r['profile']['company_name'] === '', 'issuer profile starts empty for each user');
[$s, $r] = req(A, 'POST', '/issuer-profile', [
    'company_name' => 'پیشگامان',
    'phone' => '۰۲۱۱۲۳۴۵',
    'address' => 'تهران',
    'logo_data' => $tinyPng,
]);
check($s === 200 && $r['profile']['company_name'] === 'پیشگامان'
    && $r['profile']['logo_data'] === $tinyPng, 'issuer profile stores company details and a validated logo');
check(req(B, 'GET', '/issuer-profile')[1]['profile']['company_name'] === '', 'issuer profile is private to its owner');
check(req(A, 'POST', '/issuer-profile', [
    'company_name' => 'پیشگامان',
    'logo_data' => 'data:image/svg+xml;base64,PHN2Zy8+',
])[0] === 422, 'issuer profile rejects unsupported logo formats');
$widget = telegramWidgetData(['id' => 1004, 'first_name' => 'Browser', 'username' => 'browser_user', 'auth_date' => time()]);
$widgetResponse = $kernel->handle('POST', '/auth/telegram', [], [], json_encode($widget));
preg_match('/tgledger_session=([a-f0-9]{64})/', $widgetResponse->headers['Set-Cookie'] ?? '', $sessionMatch);
$browserCookie = 'tgledger_session=' . ($sessionMatch[1] ?? '');
check($widgetResponse->status === 200 && isset($sessionMatch[1]), 'valid Telegram Login Widget data creates an HttpOnly session cookie');
$browserMe = $kernel->handle('GET', '/me', ['Cookie' => $browserCookie], [], '');
check($browserMe->status === 200 && json_decode($browserMe->json(), true)['user']['id'] === 1004, 'browser session authenticates protected API routes');
$badWidget = $widget;
$badWidget['first_name'] = 'forged';
check($kernel->handle('POST', '/auth/telegram', [], [], json_encode($badWidget))->status === 401, 'tampered Telegram Login Widget data → 401');
$staleWidget = telegramWidgetData(['id' => 1004, 'first_name' => 'Browser', 'auth_date' => time() - 301]);
check($kernel->handle('POST', '/auth/telegram', [], [], json_encode($staleWidget))->status === 401, 'stale Telegram Login Widget data → 401');
$logout = $kernel->handle('POST', '/auth/logout', ['Cookie' => $browserCookie], [], '{}');
check($logout->status === 200 && $kernel->handle('GET', '/me', ['Cookie' => $browserCookie], [], '')->status === 401, 'browser logout revokes the session');
$hdr = $kernel->handle('GET', '/me', ['Authorization' => 'tma ' . initData(A)], [], '');
check($hdr->status === 200, 'Authorization: tma … also accepted');
$dev = $kernel->handle('GET', '/me', ['X-Dev-Auth' => ':1001'], [], '');
check($dev->status === 401, 'dev auth is off by default');
check(req(A, 'GET', '/nope')[0] === 404 && req(A, 'DELETE', '/me')[0] === 405, '404 / 405');

echo "People & transactions\n";
[$s, $r] = req(A, 'POST', '/people', ['name' => 'علی']);
$ali = $r['person']['id'] ?? 0;
check($s === 200 && $ali > 0, 'create person');
check(req(A, 'POST', '/people', ['name' => 'علی'])[0] === 422, 'duplicate name → 422');
[$s, $r] = req(A, 'POST', '/transactions', ['contact_id' => $ali, 'type' => 'add', 'amount_text' => '۲ میلیون', 'reason' => 'ناهار']);
check($s === 200 && $r['balance'] === 2000000 && $r['transaction']['reason'] === 'ناهار', 'add via amount_text "۲ میلیون"');
check(str_contains($r['transaction']['day'], '۱۴۰۵') && preg_match('/^[۰-۹]{2}:[۰-۹]{2}$/u', $r['transaction']['time']) === 1, 'tx has Jalali day + time');
[$s, $r] = req(A, 'POST', '/transactions', ['contact_id' => $ali, 'type' => 'sub', 'amount' => 500000, 'reason' => 'قبض']);
$txSub = $r['transaction']['id'] ?? 0;
check($r['balance'] === 1500000 && $r['person']['balance'] === 1500000, 'sub via int amount, balance 1,500,000');
check(req(A, 'POST', '/transactions', ['contact_id' => $ali, 'type' => 'zzz', 'amount' => 5])[0] === 422, 'bad type → 422');
check(req(A, 'POST', '/transactions', ['contact_id' => $ali, 'type' => 'add', 'amount' => -5])[0] === 422, 'negative amount → 422');
check(req(A, 'POST', '/transactions', ['contact_id' => $ali, 'type' => 'add', 'amount_text' => 'abc'])[0] === 422, 'garbage amount → 422');
check(req(A, 'POST', '/transactions', ['contact_id' => $ali, 'type' => 'add', 'amount' => 99999999999999999])[0] === 422, 'absurd amount → 422');

[$s, $r] = req(A, 'GET', "/people/{$ali}");
check($r['person']['balance'] === 1500000 && count($r['transactions']['rows']) === 2, 'person detail + transactions');
check($r['transactions']['rows'][0]['running'] === 1500000 && $r['transactions']['rows'][1]['running'] === 2000000, 'rows carry running balance (newest first)');
[$s, $r] = req(A, 'GET', '/transactions', null, ['per' => 1, 'page' => 2]);
check($r['page'] === 2 && $r['pages'] === 2 && $r['total'] === 2 && count($r['rows']) === 1 && $r['rows'][0]['contact_name'] === 'علی', 'feed pagination with contact name');
check(count(req(A, 'GET', '/people')[1]['people']) === 1, 'people list');
[$s, $r] = req(A, 'GET', '/me');
check($r['summary']['receivable'] === 1500000 && $r['summary']['count'] === 1 && $r['bot'] === 'ledger_bot', '/me summary');

$jalaliToday = \App\Support\Jalali::fromIso(\App\Support\Jalali::todayIso());
$currentMonth = sprintf('%04d-%02d', $jalaliToday[0], $jalaliToday[1]);
[$s, $r] = req(A, 'GET', '/monthly-flow', null, ['month' => $currentMonth, 'account_scope' => 'personal']);
check($s === 200 && $r['month'] === $currentMonth && count($r['months']) === 12
    && $r['deposit']['total'] === 2000000 && $r['withdrawal']['total'] === 500000
    && $r['deposit']['average_per_transaction'] === 2000000 && $r['net'] === 1500000,
    'monthly flow aggregates selected Jalali month and returns month options and averages');
[$s, $r] = req(A, 'POST', '/people', ['name' => 'حساب خانواده', 'account_scope' => 'family']);
$family = $r['person']['id'] ?? 0;
req(A, 'POST', '/transactions', ['contact_id' => $family, 'type' => 'add', 'amount' => 70000]);
[$s, $r] = req(A, 'GET', '/monthly-flow', null, ['month' => $currentMonth, 'account_scope' => 'family']);
check($s === 200 && $r['deposit']['total'] === 70000 && $r['withdrawal']['total'] === 0,
    'monthly flow isolates family ledger');
check(req(A, 'GET', '/monthly-flow', null, ['month' => $currentMonth, 'account_scope' => 'other'])[0] === 422
    && req(A, 'GET', '/monthly-flow', null, ['month' => $currentMonth . '-01'])[0] === 422
    && req(A, 'GET', '/monthly-flow', null, ['month' => sprintf('%04d-01', $jalaliToday[0] + 1)])[0] === 422,
    'monthly flow rejects invalid scope, malformed month and future month');

[$s, $r] = req(A, 'POST', "/transactions/{$txSub}/void");
check($s === 200 && $r['balance'] === 2000000, 'void restores balance');
check(req(A, 'POST', "/transactions/{$txSub}/void")[0] === 404, 'void twice → 404');
[$s, $r] = req(A, 'GET', '/monthly-flow', null, ['month' => $currentMonth, 'account_scope' => 'personal']);
check($s === 200 && $r['withdrawal']['total'] === 0 && $r['transaction_count'] === 1,
    'monthly flow excludes voided transactions');
check(req(A, 'POST', "/people/{$ali}/update", ['name' => 'علی رضا'])[1]['person']['name'] === 'علی رضا', 'rename');

echo "Isolation\n";
check(req(B, 'GET', "/people/{$ali}")[0] === 404, "B cannot read A's person");
check(req(B, 'POST', '/transactions', ['contact_id' => $ali, 'type' => 'add', 'amount' => 1])[0] === 422, "B cannot record on A's person");
check(req(B, 'POST', "/people/{$ali}/delete")[0] === 404, "B cannot delete A's person");
check(req(B, 'GET', '/transactions', null, ['contact_id' => $ali])[0] === 404, "B cannot list A's transactions");
check(req(B, 'GET', '/people')[1]['people'] === [], "B's people list is empty");
$firstTx = req(A, 'GET', '/transactions')[1]['rows'][0]['id'];
check(req(B, 'POST', "/transactions/{$firstTx}/void")[0] === 404, "B cannot void A's transaction");

echo "Friend link & claims\n";
[$s, $r] = req(A, 'POST', "/people/{$ali}/invite");
preg_match('#start=i_([0-9a-f]{16})$#', $r['url'] ?? '', $m);
check($s === 200 && !empty($m[1]), 'invite url');
$app->di->get(\App\Service\LinkService::class)->accept(B, $m[1] ?? '');
$reminderStart = count($tg->sent);
[$s, $r] = req(A, 'POST', "/people/{$ali}/remind");
$reminderMessages = array_slice($tg->sent, $reminderStart);
check($s === 200 && $r['sent_count'] === 1 && $r['recipient_count'] === 1
    && count(array_filter($reminderMessages, fn($x) =>
        $x[0] === 'sendMessage' && ($x[1]['chat_id'] ?? 0) === B
        && str_contains($x[1]['text'] ?? '', 'یادآوری دوستانه')
    )) === 1,
    'owner can send a friendly reminder to a linked contact');
check(req(A, 'POST', "/people/{$ali}/remind")[0] === 422, 'account reminders are rate-limited to once per 24 hours');
check(req(B, 'POST', "/people/{$ali}/remind")[0] === 404, 'a shared account member cannot send owner reminders');
[$s, $r] = req(B, 'GET', '/shared');
$acc = $r['accounts'][0] ?? [];
check(count($r['accounts']) === 1 && $acc['balance'] === 2000000 && $acc['owner']['id'] === A, 'friend sees the shared account');
[$s, $r] = req(B, 'GET', "/shared/{$acc['id']}");
check(count($r['transactions']['rows']) === 1 && $r['account']['balance'] === 2000000, 'friend sees its transactions (voided hidden)');
check(req(C, 'GET', "/shared/{$acc['id']}")[0] === 404, 'a third user cannot see it');
check(req(B, 'GET', "/people/{$ali}")[0] === 404, 'friend cannot use owner endpoints');
check(req(B, 'POST', '/transactions', ['contact_id' => $ali, 'type' => 'sub', 'amount' => 1])[0] === 422, 'friend cannot record directly');

[$s, $r] = req(B, 'POST', '/claims', ['contact_id' => $ali, 'amount_text' => '300k', 'reason' => 'کارت']);
$claimId = $r['claim_id'] ?? 0;
check($s === 200 && $claimId > 0, 'friend creates a claim');
check(req(A, 'GET', '/people/' . $ali)[1]['person']['balance'] === 2000000, 'claim does not touch the ledger');
[$s, $r] = req(A, 'GET', '/claims');
check(count($r['claims']) === 1 && $r['claims'][0]['amount'] === 300000 && $r['claims'][0]['claimant'] === 'کاربر' || $r['claims'][0]['claimant'] !== '', 'owner sees pending claim');
check(req(B, 'POST', "/claims/{$claimId}/approve")[0] === 422, 'claimant cannot approve own claim');
[$s, $r] = req(A, 'POST', "/claims/{$claimId}/approve");
check($s === 200 && $r['balance'] === 1700000, 'owner approves → balance 1,700,000');
check(req(A, 'POST', "/claims/{$claimId}/approve")[0] === 422, 'approve twice → 422');
check(req(B, 'GET', '/shared')[1]['accounts'][0]['balance'] === 1700000, 'friend sees updated balance');
check(array_filter($tg->sent, fn($x) => $x[0] === 'sendMessage' && ($x[1]['chat_id'] ?? 0) === B) !== [], 'friend got a bot DM about it');
[$s, $r] = req(B, 'POST', '/claims', ['contact_id' => $ali, 'amount' => 1000]);
check(req(A, 'POST', "/claims/{$r['claim_id']}/reject")[0] === 200 && req(A, 'GET', '/claims')[1]['claims'] === [], 'reject works and clears pending');
check(req(B, 'POST', "/shared/{$acc['id']}/leave")[0] === 200 && req(B, 'GET', '/shared')[1]['accounts'] === [], 'friend can leave');

echo "Organizations (multi-member sharing)\n";
[$s, $r] = req(A, 'POST', '/people', [
    'name' => 'شرکت تست',
    'contact_type' => 'organization',
    'phone' => '۰۲۱۱۲۳۴۵۶',
    'address' => 'تهران، خیابان نمونه',
]);
$org = $r['person'] ?? [];
$orgId = (int)($org['id'] ?? 0);
check($s === 200 && $org['contact_type'] === 'organization' && $org['member_count'] === 0
    && $org['phone'] === '۰۲۱۱۲۳۴۵۶' && $org['address'] === 'تهران، خیابان نمونه',
    'create an organization with contact details');
preg_match('#start=i_([0-9a-f]{16})$#', req(A, 'POST', "/people/{$orgId}/invite")[1]['url'] ?? '', $orgInvite1);
check(isset($orgInvite1[1]), 'create a single-use organization invite');
$app->di->get(\App\Service\LinkService::class)->accept(B, $orgInvite1[1]);
preg_match('#start=i_([0-9a-f]{16})$#', req(A, 'POST', "/people/{$orgId}/invite")[1]['url'] ?? '', $orgInvite2);
$orgInvite2Token = $orgInvite2[1] ?? '';
$duplicateJoin = false;
try {
    $app->di->get(\App\Service\LinkService::class)->accept(B, $orgInvite2Token);
} catch (\App\Support\UserError) {
    $duplicateJoin = true;
}
check($duplicateJoin, 'one user cannot join the same organization more than once');
$app->di->get(\App\Service\LinkService::class)->accept(C, $orgInvite2Token);
check(req(C, 'GET', '/shared')[1]['accounts'][0]['name'] === 'شرکت تست', 'a second invite joins another member to the organization');
[$s, $r] = req(A, 'GET', "/people/{$orgId}");
check($s === 200 && $r['person']['member_count'] === 2 && count($r['members']) === 2, 'owner can see organization members');
check(req(B, 'GET', "/shared/{$orgId}")[0] === 200 && req(C, 'GET', "/shared/{$orgId}")[0] === 200, 'all invited members can read the shared organization account');
check(req(B, 'GET', "/people/{$orgId}")[0] !== 200, 'organization members cannot access owner-only person routes');
check(req(B, 'POST', '/transactions', ['contact_id' => $orgId, 'type' => 'add', 'amount' => 1])[0] === 422,
    'organization members cannot write to the ledger until trusted');
[$s, $r] = req(A, 'POST', "/people/{$orgId}/update", ['invoice_note' => "شماره کارت: ۶۰۶۳\nبه نام کاربر"]);
check($s === 200 && $r['person']['invoice_note'] === "شماره کارت: ۶۰۶۳\nبه نام کاربر",
    'organization owner can save a multiline default invoice note');
check(req(B, 'POST', "/people/{$orgId}/update", ['invoice_note' => 'دسترسی غیرمجاز'])[0] === 404,
    'organization members cannot change the default invoice note');
check(req(A, 'POST', "/people/{$ali}/update", ['invoice_note' => 'فقط برای سازمان'])[0] === 422,
    'personal contacts cannot have an organization invoice note');
check(req(A, 'POST', "/people/{$orgId}/update", ['invoice_note' => str_repeat('الف', 1001)])[0] === 422,
    'organization default invoice notes have a bounded length');
[$s, $r] = req(A, 'POST', "/people/{$orgId}/update", ['phone' => '۰۲۱۹۹۹', 'address' => 'نشانی جدید']);
check($s === 200 && $r['person']['phone'] === '۰۲۱۹۹۹' && $r['person']['address'] === 'نشانی جدید',
    'organization contact details can be edited');
[$s, $r] = req(A, 'POST', "/people/{$orgId}/update", ['logo_data' => $tinyPng]);
check($s === 200 && $r['person']['logo_data'] === $tinyPng
    && req(A, 'GET', "/people/{$orgId}")[1]['person']['logo_data'] === $tinyPng,
    'organization logo is saved and returned on its details page');
check(!array_key_exists('logo_data', req(A, 'GET', '/people')[1]['people'][0] ?? []),
    'organization logos are excluded from the large people-list response');
check(req(B, 'POST', "/people/{$orgId}/update", ['phone' => 'غیرمجاز'])[0] === 404,
    'organization members cannot change contact details');
check(req(A, 'POST', "/people/{$ali}/update", ['phone' => '۰۹۱۲'])[0] === 422,
    'personal contacts cannot have organization contact details');
$invoicePdfStart = count($tg->documents);
[$s, $r] = req(A, 'POST', "/people/{$orgId}/invoices", [
    'items' => [
        ['description' => 'طراحی سایت', 'quantity' => 2, 'unit_price' => 5000, 'discount_percent' => 10],
        ['description' => 'پشتیبانی', 'quantity' => 1, 'unit_price' => 5000, 'discount_percent' => 0],
    ],
]);
$itemInvoiceDocuments = array_slice($tg->documents, $invoicePdfStart);
$itemInvoiceChats = array_column($itemInvoiceDocuments, 'chat_id');
sort($itemInvoiceChats);
$invoiceStored = $app->di->get(\App\Core\Database::class)->one(
    'SELECT i.invoice_no, i.subtotal, i.discount_total, i.total, i.invoice_note,
            COUNT(ii.id) AS item_count, SUM(ii.quantity) AS quantity_count
       FROM organization_invoices i
       JOIN organization_invoice_items ii ON ii.invoice_id = i.id
      WHERE i.invoice_no = ? GROUP BY i.id',
    [$r['invoice_no'] ?? '']
);
check($s === 200 && $r['total'] === 14000 && $r['discount_total'] === 1000
    && str_starts_with($r['invoice_no'] ?? '', 'ORG-INV-')
    && $r['balance'] === 14000
    && $invoiceStored !== null && (int)$invoiceStored['item_count'] === 2
    && (int)$invoiceStored['quantity_count'] === 3 && $invoiceStored['invoice_note'] === "شماره کارت: ۶۰۶۳\nبه نام کاربر",
    'itemized invoice calculates discount, links items, uses default note, and records one ledger balance');
check($itemInvoiceChats === [A, B, C]
    && count(array_filter($itemInvoiceDocuments, fn($document) => $document['pdf'] && !is_file($document['path']))) === 3,
    'itemized invoice PDF is sent to owner and each active organization member');
check(req(B, 'POST', "/people/{$orgId}/invoices", [
    'items' => [['description' => 'غیرمجاز', 'quantity' => 1, 'unit_price' => 1]],
])[0] === 404, 'organization members cannot issue invoices');
check(req(A, 'POST', "/people/{$ali}/invoices", [
    'items' => [['description' => 'نامعتبر', 'quantity' => 1, 'unit_price' => 1]],
])[0] === 422, 'personal contacts cannot issue organization invoices');
check(req(A, 'POST', "/people/{$orgId}/invoices", [
    'items' => [['description' => '', 'quantity' => 1, 'unit_price' => 1]],
])[0] === 422, 'invalid invoice items are rejected');
$invoiceNoteEvent = null;
$app->di->get(\App\Core\EventBus::class)->on('tx.recorded', static function (array $event) use (&$invoiceNoteEvent, $orgId): void {
    if ((int)$event['contact_id'] === $orgId) {
        $invoiceNoteEvent = $event['invoice_note'] ?? null;
    }
});
$orgNotifyStart = count($tg->sent);
$orgPdfStart = count($tg->documents);
req(A, 'POST', '/transactions', [
    'contact_id' => $orgId,
    'type' => 'add',
    'amount' => 50000,
    'reason' => 'ثبت سازمان',
    'invoice_note' => 'توضیح اختصاصی این فاکتور',
]);
$orgDetail = req(A, 'GET', "/people/{$orgId}")[1]['person'];
check($invoiceNoteEvent === 'توضیح اختصاصی این فاکتور'
    && $orgDetail['invoice_note'] === "شماره کارت: ۶۰۶۳\nبه نام کاربر",
    'a transaction-specific invoice note is kept separate from the organization default');
$orgNotifications = array_values(array_filter(array_slice($tg->sent, $orgNotifyStart), fn($x) => $x[0] === 'sendMessage'));
$orgNotificationChats = array_column(array_map(fn($x) => $x[1], $orgNotifications), 'chat_id');
$orgDocuments = array_slice($tg->documents, $orgPdfStart);
$orgDocumentChats = array_column($orgDocuments, 'chat_id');
sort($orgDocumentChats);
check(req(B, 'GET', "/shared/{$orgId}")[1]['transactions']['total'] === 2
    && req(C, 'GET', "/shared/{$orgId}")[1]['transactions']['total'] === 2
    && in_array(B, $orgNotificationChats, true) && in_array(C, $orgNotificationChats, true)
    && $orgDocumentChats === [A, B, C]
    && count(array_filter($orgDocuments, fn($document) =>
        $document['pdf'] && $document['filename'] !== '' && !is_file($document['path'])
    )) === 3,
    'organization transactions notify all members and send each a valid PDF invoice');
check(req(1004, 'GET', "/shared/{$orgId}")[0] === 404, 'non-members cannot read organization history');
[$s, $r] = req(C, 'POST', '/claims', ['contact_id' => $orgId, 'amount' => 25000, 'reason' => 'پرداخت عضو']);
$orgClaimId = (int)($r['claim_id'] ?? 0);
check($s === 200 && $orgClaimId > 0, 'organization member can submit a payment claim');
check(req(A, 'POST', "/claims/{$orgClaimId}/reject")[0] === 200, 'organization owner retains approval control');
[$s, $r] = req(B, 'POST', '/claims', ['contact_id' => $orgId, 'amount' => 10000, 'reason' => 'اعلام پرداخت']);
$approvedOrgClaimId = (int)($r['claim_id'] ?? 0);
$approvedOrgPdfStart = count($tg->documents);
$approvedOrgClaim = req(A, 'POST', "/claims/{$approvedOrgClaimId}/approve");
$approvedOrgDocuments = array_slice($tg->documents, $approvedOrgPdfStart);
$approvedOrgChats = array_column($approvedOrgDocuments, 'chat_id');
sort($approvedOrgChats);
check($approvedOrgClaim[0] === 200 && $approvedOrgChats === [A, B, C]
    && count(array_filter($approvedOrgDocuments, fn($document) => $document['pdf'] && !is_file($document['path']))) === 3,
    'approved organization payment claims also send invoices to the owner and all active members');
check(req(B, 'POST', "/people/{$orgId}/members/" . C . "/remove")[0] === 404, 'a member cannot remove another organization member');
check(req(A, 'POST', "/people/{$orgId}/members/" . C . "/remove")[0] === 200
    && req(C, 'GET', '/shared')[1]['accounts'] === []
    && count(req(B, 'GET', '/shared')[1]['accounts']) === 1, 'owner can revoke one member without disconnecting the others');
check(req(A, 'POST', '/people', ['name' => 'bad type', 'contact_type' => 'invalid'])[0] === 422, 'invalid contact type is rejected');

echo "Settlement (تسویه)\n";
[$s, $r] = req(A, 'POST', '/people', ['name' => 'سارا']);
$sara = $r['person']['id'];
req(A, 'POST', '/transactions', ['contact_id' => $sara, 'type' => 'add', 'amount' => 1000000, 'reason' => 'قرض']);
[$s, $r] = req(A, 'POST', "/people/{$sara}/settle", ['title' => 'x']);
check($s === 422, 'cannot settle while the balance is not zero');
check(req(A, 'GET', "/people/{$sara}")[1]['settle']['ok'] === false, 'settle status = not ok');
[$s, $r] = req(A, 'POST', '/transactions', ['contact_id' => $sara, 'type' => 'sub', 'amount' => 1000000, 'reason' => 'پرداخت']);
$lastTx = $r['transaction']['id'];
check(req(A, 'GET', "/people/{$sara}")[1]['settle']['ok'] === true, 'settle status = ok at zero');
check(req(A, 'POST', "/people/{$sara}/settle", ['title' => '  '])[0] === 422, 'empty title → 422');
check(req(B, 'POST', "/people/{$sara}/settle", ['title' => 'x'])[0] === 404, "B cannot settle A's person");
[$s, $r] = req(A, 'POST', "/people/{$sara}/settle", ['title' => 'تسویه آذر']);
$sid = $r['settlement']['id'] ?? 0;
check($s === 200 && $sid > 0 && $r['settlement']['tx_count'] === 2 && $r['balance'] === 0, 'settle at zero → archived 2 rows');
[$s, $r] = req(A, 'GET', "/people/{$sara}");
check($r['transactions']['total'] === 0 && $r['settlements'][0]['title'] === 'تسویه آذر' && $r['settle']['ok'] === false, 'open statement is empty, history lists the title');
check(req(A, 'POST', "/people/{$sara}/settle", ['title' => 'again'])[0] === 422, 'nothing new to settle → 422');
check(req(A, 'POST', "/transactions/{$lastTx}/void")[0] === 422, 'settled rows cannot be voided');
[$s, $r] = req(A, 'GET', "/people/{$sara}", null, ['scope' => (string)$sid]);
check($r['transactions']['total'] === 2 && $r['transactions']['rows'][0]['running'] === 0, 'old period readable by settlement id');
req(A, 'POST', '/transactions', ['contact_id' => $sara, 'type' => 'add', 'amount' => 70000, 'reason' => 'جدید']);
[$s, $r] = req(A, 'GET', "/people/{$sara}");
check($r['transactions']['total'] === 1 && $r['person']['balance'] === 70000 && $r['transactions']['rows'][0]['running'] === 70000, 'new period starts fresh; balance continues');
check(req(A, 'GET', "/people/{$sara}", null, ['scope' => 'all'])[1]['transactions']['total'] === 3, 'scope=all shows everything');
check(req(B, 'GET', "/people/{$sara}", null, ['scope' => (string)$sid])[0] === 404, "B cannot read A's settlement");
$before = count($tg->sent);
check(req(A, 'POST', '/export', ['contact_id' => $sara])[0] === 200 && $tg->docExisted, 'default export = open period only');
check(req(A, 'POST', '/export', ['contact_id' => $sara, 'scope' => (string)$sid])[0] === 200, 'export of a closed settlement');
check(req(A, 'POST', '/export', ['contact_id' => $sara, 'scope' => 'all'])[0] === 200, 'export of everything');
$openPdfStart = count($tg->documents);
$openPdfStatus = req(A, 'POST', '/export', ['contact_id' => $sara, 'format' => 'pdf'])[0];
$openPdf = $tg->documents[$openPdfStart] ?? [];
check($openPdfStatus === 200 && ($openPdf['pdf'] ?? false)
    && str_ends_with((string)($openPdf['filename'] ?? ''), '.pdf') && !is_file((string)($openPdf['path'] ?? '')),
    'PDF export sends the current statement as a PDF');
$archivedPdfStart = count($tg->documents);
$archivedPdfStatus = req(A, 'POST', '/export', ['contact_id' => $sara, 'scope' => (string)$sid, 'format' => 'pdf'])[0];
$archivedPdf = $tg->documents[$archivedPdfStart] ?? [];
check($archivedPdfStatus === 200 && ($archivedPdf['pdf'] ?? false)
    && str_ends_with((string)($archivedPdf['filename'] ?? ''), '.pdf') && !is_file((string)($archivedPdf['path'] ?? '')),
    'PDF export sends the selected archived statement as a PDF');
check(req(A, 'POST', '/export', ['contact_id' => $sara, 'scope' => 'zzz'])[0] === 422, 'bad scope → 422');
$other = req(A, 'POST', '/people', ['name' => 'مریم'])[1]['person']['id'];
check(req(A, 'POST', '/export', ['contact_id' => $other, 'scope' => (string)$sid])[0] === 422, 'settlement of another person is rejected');

echo "Installments (وام / چک / قرض)\n";
preg_match('#start=i_([0-9a-f]{16})$#', req(A, 'POST', "/people/{$ali}/invite")[1]['url'] ?? '', $mm);
$app->di->get(\App\Service\LinkService::class)->accept(B, $mm[1] ?? '');   // B (who left earlier) is linked again
$balAli0 = req(A, 'GET', "/people/{$ali}")[1]['person']['balance'];
[$s, $r] = req(A, 'POST', '/plans', ['kind' => 'loan', 'direction' => 'lent', 'title' => 'وام ماشین', 'contact_id' => $ali,
    'first_due' => '1405/10/10', 'count' => 3, 'amount' => 100000, 'remind_before' => 1]);
$plan = $r['plan'] ?? [];
check($s === 200 && count($plan['parts']) === 3 && $plan['total'] === 300000, 'create a 3-part loan for a person');
check([$plan['parts'][0]['short'], $plan['parts'][1]['short'], $plan['parts'][2]['short']] === ['۱۴۰۵/۱۰/۱۰', '۱۴۰۵/۱۱/۱۰', '۱۴۰۵/۱۲/۱۰'], 'parts are monthly on the same Jalali day');
check(req(A, 'GET', "/people/{$ali}")[1]['person']['balance'] === $balAli0 + 300000, 'plan is mirrored into the person account');
$p1 = $plan['parts'][0]['id']; $p2 = $plan['parts'][1]['id'];

[$s, $r] = req(A, 'POST', '/plans', ['kind' => 'debt', 'title' => 't', 'first_due' => '1405/01/31', 'count' => 3, 'total' => 100]);
check($s === 200 && array_column($r['plan']['parts'], 'amount') === [33, 33, 34], 'total is split; the remainder goes to the last part');
check(array_column($r['plan']['parts'], 'short') === ['۱۴۰۵/۰۱/۳۱', '۱۴۰۵/۰۲/۳۱', '۱۴۰۵/۰۳/۳۱'], 'no contact → standalone plan, month-end days kept');
check(req(A, 'POST', '/plans', ['first_due' => '1405/07/31', 'count' => 2, 'amount' => 5])[0] === 422, 'impossible date → 422');
check(req(A, 'POST', '/plans', ['first_due' => '1405/01/01', 'count' => 0, 'amount' => 5])[0] === 422, 'zero parts → 422');
check(req(A, 'POST', '/plans', ['first_due' => '1405/01/01', 'count' => 500, 'amount' => 5])[0] === 422, 'too many parts → 422');
check(req(A, 'POST', '/plans', ['first_due' => '1405/01/01', 'count' => 2, 'amount' => 0])[0] === 422, 'zero amount → 422');
check(req(A, 'POST', '/plans', ['first_due' => '1405/01/01', 'count' => 2, 'amount' => 5, 'contact_id' => 999999])[0] === 422, 'unknown person → 422');
check(req(B, 'POST', '/plans', ['first_due' => '1405/01/01', 'count' => 1, 'amount' => 5, 'contact_id' => $ali])[0] === 422, "B cannot attach a plan to A's person");

[$s, $r] = req(A, 'GET', '/plans');
check(count($r['plans']) === 2 && $r['to_receive'] >= 300000, 'plans list with totals');
check($r['summary']['receive']['remaining_n'] >= 3 && $r['summary']['pay']['remaining_n'] >= 0, 'separate plan summaries include remaining counts');
check(array_key_exists('side', $r['plans'][0]) && array_key_exists('remaining_n', $r['plans'][0]) && array_key_exists('next_installment_amount', $r['plans'][0]), 'plan rows expose section side and installment progress');
$editBody = ['kind' => 'loan', 'direction' => 'lent', 'title' => 'وام ماشین', 'contact_id' => $ali,
    'account_scope' => 'family', 'remind_before' => 1, 'shared' => true, 'in_ledger' => true,
    'ref_no' => '', 'note' => '', 'first_due' => '1405/10/10'];
[$s, $r] = req(A, 'POST', "/plans/{$plan['id']}/update", $editBody);
check($s === 200 && $r['plan']['account_scope'] === 'family'
    && $r['plan']['first_due'] === '۱۴۰۵/۱۰/۱۰'
    && req(A, 'GET', "/people/{$ali}")[1]['person']['account_scope'] === 'family',
    'editing a loan to family scope moves its contact and preserves the first due date');
check(req(A, 'POST', "/plans/{$plan['id']}/update", array_replace($editBody, ['account_scope' => 'personal']))[0] === 200, 'plan scope can be switched back');
check(req(B, 'GET', "/plans/{$plan['id']}")[0] === 422 || req(B, 'GET', "/plans/{$plan['id']}")[0] === 404, "B cannot open A's plan through owner endpoints");
check(req(C, 'GET', "/shared-plans/{$plan['id']}")[0] !== 200, 'a stranger cannot see the shared plan');

[$s, $r] = req(B, 'GET', '/shared-plans');
check($s === 200 && count($r['plans']) === 1 && $r['plans'][0]['side'] === 'pay' && $r['plans'][0]['owner'] !== '', 'linked friend sees the plan as something he pays');
[$s, $r] = req(B, 'GET', "/shared-plans/{$plan['id']}");
check($r['plan']['parts'][0]['can_claim'] === true && $r['plan']['parts'][0]['can_pay'] === false, 'friend can only announce "I paid"');
check(req(B, 'POST', "/installments/{$p1}/paid")[0] !== 200, 'friend cannot mark paid');
$m0 = count($tg->sent);
[$s, $r] = req(B, 'POST', "/installments/{$p1}/claim");
check($s === 200 && $r['plan']['parts'][0]['status'] === 'claimed', 'friend announces a payment');
check(req(B, 'POST', "/installments/{$p1}/claim")[0] === 422, 'cannot announce twice');
$dm = array_values(array_filter(array_slice($tg->sent, $m0), fn($x) => $x[0] === 'sendMessage' && $x[1]['chat_id'] === A));
check($dm !== [] && str_contains(json_encode($dm[0][1]['reply_markup']), 'i:ok:' . $p1), 'owner gets a DM with approve / reject buttons');
check(req(A, 'GET', "/plans/{$plan['id']}")[1]['plan']['parts'][0]['can_reject'] === true, 'owner can reject');
check(req(A, 'POST', "/installments/{$p1}/reject")[1]['plan']['parts'][0]['status'] === 'pending', 'reject puts it back to pending');
req(B, 'POST', "/installments/{$p1}/claim");
$balBefore = req(A, 'GET', "/people/{$ali}")[1]['person']['balance'];
[$s, $r] = req(A, 'POST', "/installments/{$p1}/paid");
check($s === 200 && $r['plan']['paid_n'] === 1 && $r['plan']['remaining'] === 200000, 'owner approves → part paid');
check(req(A, 'GET', "/people/{$ali}")[1]['person']['balance'] === $balBefore - 100000, 'payment reduces the person balance');
check(req(A, 'POST', "/installments/{$p1}/paid")[0] === 422, 'paying twice → 422 (no double ledger row)');
check(req(A, 'GET', "/people/{$ali}")[1]['person']['balance'] === $balBefore - 100000, 'balance unchanged after the duplicate attempt');
check(req(A, 'POST', "/plans/{$plan['id']}/cancel")[0] === 422, 'cannot cancel a plan with payments');
check(req(A, 'POST', "/installments/{$p1}/undo")[1]['plan']['paid_n'] === 0 && req(A, 'GET', "/people/{$ali}")[1]['person']['balance'] === $balBefore, 'undo restores the balance');
req(A, 'POST', "/installments/{$p1}/paid"); req(A, 'POST', "/installments/{$p2}/paid");
$last = $plan['parts'][2]['id'];
$r = req(A, 'POST', "/installments/{$last}/paid")[1];
check($r['closed'] === true && $r['plan']['closed'] === true, 'last part closes the plan');

// own plan of a user without any contact (B tracks his own cheque)
[$s, $r] = req(B, 'POST', '/plans', ['kind' => 'cheque', 'direction' => 'borrowed', 'title' => 'چک اجاره', 'ref_no' => '123456',
    'parts' => [['due' => \App\Support\Jalali::shortIso(\App\Support\Jalali::todayIso()), 'amount' => 5000000]]]);
$chq = $r['plan']['parts'][0]['id'] ?? 0;
check($s === 200 && $r['plan']['side'] === 'pay' && $r['plan']['contact_id'] === null && $r['plan']['ref_no'] === '123456', 'a user can register his own cheque');
check(req(A, 'POST', "/installments/{$chq}/paid")[0] === 422, "A cannot touch B's own cheque");
check(req(B, 'GET', '/upcoming')[1]['mine'][0]['days'] === 0, 'due today is "0 days"');
$farDue = gmdate('Y-m-d', strtotime(\App\Support\Jalali::todayIso() . ' +48 days'));
[$s, $farPlan] = req(B, 'POST', '/plans', ['kind' => 'loan', 'title' => 'وام دور', 'first_due' => $farDue, 'count' => 1, 'amount' => 100]);
$upcomingB = req(B, 'GET', '/upcoming')[1]['mine'];
check($s === 200 && count(array_filter($upcomingB, fn($i) => $i['plan_id'] === $farPlan['plan']['id'])) === 0, 'installments due in more than 30 days are excluded from upcoming');

// reminders
$m0 = count($tg->sent);
[$s, $r] = req(A, 'POST', '/plans', ['kind' => 'loan', 'direction' => 'lent', 'title' => 'وام امروز', 'contact_id' => $ali, 'first_due' => \App\Support\Jalali::shortIso(\App\Support\Jalali::todayIso()), 'count' => 1, 'amount' => 1000]);
$todayPart = $r['plan']['parts'][0]['id'];
$rem = $app->di->get(\App\Service\ReminderService::class);
$res = $rem->run(null, true);
$sentTo = [];
foreach (array_slice($tg->sent, $m0) as $x) { if ($x[0] === 'sendMessage' && str_contains(json_encode($x[1]['reply_markup'] ?? []), (string)$todayPart)) { $sentTo[$x[1]['chat_id']] = json_encode($x[1]['reply_markup']); } }
check(isset($sentTo[A]) && str_contains($sentTo[A], "i:paid:{$todayPart}"), 'reminder → owner with a "received" button');
check(isset($sentTo[B]) && str_contains($sentTo[B], "i:claim:{$todayPart}"), 'reminder → linked friend with an "I paid" button');
check(isset($sentTo[B]) === true && $res['parts'] >= 1, 'reminder run reports what it did');
check($rem->run(null, true)['parts'] === 0, 'the same day is never reminded twice');
req(A, 'POST', "/installments/{$todayPart}/paid");

$nPlans = count(req(A, 'GET', '/plans')[1]['plans']);
$pc = req(A, 'POST', '/plans', ['title' => 'x', 'contact_id' => $ali, 'first_due' => '1406/01/01', 'count' => 2, 'amount' => 7000])[1]['plan'];
$balNow = req(A, 'GET', "/people/{$ali}")[1]['person']['balance'];
check(req(A, 'POST', "/plans/{$pc['id']}/cancel")[0] === 200 && req(A, 'GET', "/people/{$ali}")[1]['person']['balance'] === $balNow - 14000, 'cancelling an unpaid plan voids its ledger row');
check(count(req(A, 'GET', '/plans')[1]['plans']) === $nPlans, 'cancelled plans disappear from the list');

[$s, $r] = req(A, 'POST', '/plans', ['kind' => 'loan', 'direction' => 'lent', 'title' => 'قسط سازمان', 'contact_id' => $orgId,
    'first_due' => \App\Support\Jalali::shortIso(\App\Support\Jalali::todayIso()), 'count' => 1, 'amount' => 50000, 'shared' => true]);
$orgPlanId = (int)($r['plan']['id'] ?? 0);
$memberPlans = req(B, 'GET', '/shared-plans')[1]['plans'];
$memberUpcoming = req(B, 'GET', '/upcoming')[1]['shared'];
check($s === 200 && $orgPlanId > 0
    && count(array_filter($memberPlans, fn($p) => $p['id'] === $orgPlanId)) === 1
    && count(array_filter($memberUpcoming, fn($p) => $p['plan_id'] === $orgPlanId)) === 1,
    'organization members can see shared loan plans and upcoming installments');
check(req(C, 'GET', "/shared-plans/{$orgPlanId}")[0] !== 200, 'removed organization members lose access to shared plans');
$previousOrgRow = $app->di->get(\App\Repo\TransactionRepo::class)->page(A, $orgId, 1, 0, 'all')[0] ?? null;
[$s, $r] = req(A, 'POST', '/transactions', [
    'contact_id' => $orgId, 'type' => 'add', 'amount' => 1000, 'reason' => 'ثبت بعدی سازمان',
]);
$previousOrgId = $app->di->get(\App\Repo\TransactionRepo::class)
    ->previousIdForContact($orgId, (int)($r['transaction']['id'] ?? 0));
check($s === 200 && $previousOrgRow !== null && $previousOrgId === (int)$previousOrgRow['id'],
    'new organization invoice can reference the preceding invoice when there is an opening balance');

echo "Trusted account access\n";
[$s, $trustedPerson] = req(A, 'POST', '/people', ['name' => 'حساب معتمد']);
$trustedPersonId = (int)($trustedPerson['person']['id'] ?? 0);
preg_match('#start=i_([0-9a-f]{16})$#', req(A, 'POST', "/people/{$trustedPersonId}/invite")[1]['url'] ?? '', $trustedInvite);
$app->di->get(\App\Service\LinkService::class)->accept(B, $trustedInvite[1] ?? '');
check(req(B, 'POST', '/transactions', ['contact_id' => $trustedPersonId, 'type' => 'add', 'amount' => 1000])[0] === 422,
    'a linked friend cannot write until the owner trusts them');
[$s, $r] = req(A, 'GET', "/people/{$trustedPersonId}");
check($s === 200 && count($r['members']) === 1 && $r['members'][0]['trusted'] === false,
    'personal account owner sees their linked friend as untrusted by default');
[$s, $r] = req(A, 'POST', "/people/{$trustedPersonId}/members/" . B . "/trust", ['trusted' => true]);
check($s === 200 && $r['members'][0]['trusted'] === true
    && req(B, 'GET', "/shared/{$trustedPersonId}")[1]['account']['trusted'] === true,
    'owner can grant trusted access to the linked friend');
req(B, 'POST', '/transactions', ['contact_id' => $trustedPersonId, 'type' => 'add', 'amount' => 1000]);
[$s, $r] = req(B, 'POST', '/transactions', ['contact_id' => $trustedPersonId, 'type' => 'sub', 'amount' => 250]);
$trustedTx = $app->di->get(\App\Core\Database::class)->one(
    'SELECT user_id, created_by FROM transactions WHERE id = ?',
    [(int)($r['transaction']['id'] ?? 0)]
);
check($s === 200 && $r['balance'] === 750 && (int)$trustedTx['user_id'] === A && (int)$trustedTx['created_by'] === B,
    'trusted friend can add and subtract while transactions remain owned and attributed correctly');
check(req(B, 'POST', "/people/{$trustedPersonId}/update", ['name' => 'تغییر غیرمجاز'])[0] === 404,
    'trusted access does not grant account-management permissions');
req(A, 'POST', "/people/{$trustedPersonId}/members/" . B . "/trust", ['trusted' => false]);
check(req(B, 'POST', '/transactions', ['contact_id' => $trustedPersonId, 'type' => 'add', 'amount' => 1])[0] === 422,
    'revoking trust immediately removes direct ledger-write access');

[$s, $trustedOrg] = req(A, 'POST', '/people', ['name' => 'سازمان با معتمد', 'contact_type' => 'organization']);
$trustedOrgId = (int)($trustedOrg['person']['id'] ?? 0);
preg_match('#start=i_([0-9a-f]{16})$#', req(A, 'POST', "/people/{$trustedOrgId}/invite")[1]['url'] ?? '', $trustedOrgInvite);
$app->di->get(\App\Service\LinkService::class)->accept(C, $trustedOrgInvite[1] ?? '');
req(A, 'POST', "/people/{$trustedOrgId}/members/" . C . "/trust", ['trusted' => true]);
[$s, $r] = req(C, 'POST', "/people/{$trustedOrgId}/invoices", [
    'items' => [['description' => 'خدمات معتمد', 'quantity' => 1, 'unit_price' => 1500]],
]);
$trustedInvoiceTx = $app->di->get(\App\Core\Database::class)->one(
    'SELECT user_id, created_by FROM transactions WHERE id = ?',
    [(int)($r['tx_id'] ?? 0)]
);
check($s === 200 && $r['total'] === 1500,
    'trusted organization member can issue an invoice');
check((int)$trustedInvoiceTx['user_id'] === A && (int)$trustedInvoiceTx['created_by'] === C,
    'trusted organization invoice is owned by the account owner and attributed to its creator');
check(req(C, 'GET', "/shared/{$trustedOrgId}")[1]['account']['trusted'] === true,
    'trusted organization member sees trusted access on the shared account');
check(req(C, 'POST', "/people/{$trustedOrgId}/update", ['invoice_note' => 'غیرمجاز'])[0] === 404,
    'trusted organization member still cannot change account settings');
req(A, 'POST', "/people/{$trustedOrgId}/members/" . C . "/remove");
check(req(C, 'GET', "/shared/{$trustedOrgId}")[0] === 404,
    'removing an organization member also removes their trusted access');

echo "Export & access policy\n";
$before = count($tg->sent);
[$s, $r] = req(A, 'POST', '/export', ['contact_id' => $ali]);
check($s === 200 && $tg->docExisted && !is_file((string)$tg->docPath), 'export sends file to the chat then deletes it');
check(req(C, 'POST', '/export')[0] === 422, 'export with no data → friendly 422');
$app2 = App::boot(APP_ROOT, [...testDb(), 'BOT_TOKEN' => TOKEN, 'BOT_USERNAME' => 'x', 'ALLOWED_USERS' => '555'], new ApiFake());
$r2 = $app2->api()->handle('GET', '/me', ['X-Init-Data' => initData(A)], [], '');
check($r2->status === 403, 'ALLOWED_USERS blocks other users on the API too');
$app3 = App::boot(APP_ROOT, [...testDb(), 'BOT_TOKEN' => TOKEN, 'BOT_USERNAME' => 'x', 'API_DEV_TOKEN' => 'devsecret'], new ApiFake());
check($app3->api()->handle('GET', '/me', ['X-Dev-Auth' => 'devsecret:42'], [], '')->status === 200
    && $app3->api()->handle('GET', '/me', ['X-Dev-Auth' => 'wrong:42'], [], '')->status === 401, 'dev auth works only with the right secret');
check(!is_file(\App\Core\Logger::$file) || filesize(\App\Core\Logger::$file) === 0, 'no exceptions logged' . (is_file(\App\Core\Logger::$file) ? ': ' . substr((string)file_get_contents(\App\Core\Logger::$file), 0, 300) : ''));

echo "\n" . ($fails === 0 ? "ALL PASSED\n" : "{$fails} FAILED\n");
exit($fails === 0 ? 0 : 1);

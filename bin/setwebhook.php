<?php
declare(strict_types=1);

// php bin/setwebhook.php           → set webhook + bot commands
// php bin/setwebhook.php delete    → remove webhook
require __DIR__ . '/../bootstrap.php';

use App\Telegram\Api;

$app = App\App::boot(APP_ROOT);
$cfg = $app->config();
$api = $app->di->get(Api::class);

if (($argv[1] ?? '') === 'delete') {
    $api->call('deleteWebhook', ['drop_pending_updates' => false]);
    echo "Webhook removed\n";
    exit(0);
}

$url = $cfg->get('WEBHOOK_URL') ?? die("WEBHOOK_URL is not set in .env\n");
$api->call('setWebhook', [
    'url' => $url,
    'secret_token' => $cfg->get('WEBHOOK_SECRET'),
    'allowed_updates' => ['message', 'callback_query', 'my_chat_member'],
    'max_connections' => 10,
]);

$api->call('setMyCommands', ['commands' => [
    ['command' => 'start', 'description' => 'منوی اصلی'],
    ['command' => 'add', 'description' => 'افزودن به حساب: /add علی 2 میلیون بابت …'],
    ['command' => 'sub', 'description' => 'کسر از حساب: /sub علی 500 هزار بابت …'],
    ['command' => 'person', 'description' => 'افراد: /person add نام'],
    ['command' => 'statement', 'description' => 'صورت‌حساب یک نفر'],
    ['command' => 'summary', 'description' => 'خلاصه همه حساب‌ها'],
    ['command' => 'export', 'description' => 'خروجی اکسل'],
    ['command' => 'undo', 'description' => 'لغو آخرین تراکنش'],
    ['command' => 'paid', 'description' => 'اعلام پرداخت (برای دوستان)'],
    ['command' => 'pending', 'description' => 'درخواست‌های منتظر تایید'],
    ['command' => 'setgroup', 'description' => 'فعال‌سازی در این گروه/تاپیک'],
    ['command' => 'help', 'description' => 'راهنما'],
]]);

if ($webapp = $cfg->get('WEBAPP_URL')) {
    $api->call('setChatMenuButton', ['menu_button' => ['type' => 'web_app', 'text' => 'دفتر', 'web_app' => ['url' => $webapp]]]);
    echo "Mini app menu button set to {$webapp}\n";
}

echo "Webhook set to {$url}\n";

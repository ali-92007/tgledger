<?php
declare(strict_types=1);

// Long-polling runner for local development / servers without HTTPS:  php bin/poll.php
require __DIR__ . '/../bootstrap.php';

use App\Core\Logger;
use App\Telegram\Api;

$app = App\App::boot(APP_ROOT);
$api = $app->di->get(Api::class);
$api->call('deleteWebhook');
echo "Polling… (Ctrl+C to stop)\n";

$offset = 0;
while (true) {
    try {
        $updates = $api->call('getUpdates', [
            'offset' => $offset, 'timeout' => 25,
            'allowed_updates' => ['message', 'callback_query', 'my_chat_member'],
        ]);
    } catch (Throwable $e) {
        Logger::error($e);
        sleep(3);
        continue;
    }
    foreach ($updates as $u) {
        $offset = (int)$u['update_id'] + 1;
        $app->handle($u);
    }
}

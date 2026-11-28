<?php
declare(strict_types=1);

// Telegram webhook endpoint.
require __DIR__ . '/../bootstrap.php';

$app = App\App::boot(APP_ROOT);

$secret = $app->config()->get('WEBHOOK_SECRET');
if ($secret !== null && !hash_equals($secret, (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) {
    http_response_code(403);
    exit;
}

$update = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($update)) {
    http_response_code(400);
    exit;
}

// Answer Telegram immediately; do the work after the response is flushed.
http_response_code(200);
header('Content-Type: application/json');
echo '{}';
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}

ignore_user_abort(true);
set_time_limit(60);
$app->handle($update);

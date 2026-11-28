<?php
declare(strict_types=1);

// Mini-app JSON API.  Works as /api.php/people  or  /api.php?r=/people (hosts without PATH_INFO).
require __DIR__ . '/../bootstrap.php';

$app = App\App::boot(APP_ROOT);

$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, 'HTTP_')) {
        $headers[str_replace('_', '-', substr($k, 5))] = (string)$v;
    }
}

$path = $_SERVER['PATH_INFO'] ?? (string)($_GET['r'] ?? '/');
$query = $_GET;
unset($query['r']);

$res = $app->api()->handle(
    (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    $path,
    $headers,
    $query,
    (string)file_get_contents('php://input')
);

http_response_code($res->status);
foreach ($res->headers as $name => $value) {
    header("{$name}: {$value}");
}
if ($res->status !== 204) {
    echo $res->json();
}

<?php
declare(strict_types=1);

// Migrations also run automatically on boot; this script is for explicit runs / CI.
require __DIR__ . '/../bootstrap.php';

$app = App\App::boot(APP_ROOT);
$n = (int)$app->di->get(App\Core\Database::class)->val('SELECT COUNT(*) FROM schema_migrations');
echo "Database is up to date ({$n} migrations applied)\n";

<?php
declare(strict_types=1);

/**
 * Minimal PSR-4 autoloader (no composer required). `composer dump-autoload` also works
 * because composer.json declares the same mapping.
 */
define('APP_ROOT', __DIR__);

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

date_default_timezone_set('Asia/Tehran');
mb_internal_encoding('UTF-8');

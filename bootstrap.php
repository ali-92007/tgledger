<?php
declare(strict_types=1);

/**
 * The application has a small local PSR-4 autoloader; Composer supplies third-party libraries.
 */
define('APP_ROOT', __DIR__);

$composerAutoload = __DIR__ . '/vendor/autoload.php';
if (!is_file($composerAutoload)) {
    $composerAutoload = '/opt/tgledger/vendor/autoload.php';
}
if (is_file($composerAutoload)) {
    require_once $composerAutoload;
}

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

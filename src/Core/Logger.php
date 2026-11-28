<?php
declare(strict_types=1);

namespace App\Core;

final class Logger
{
    public static ?string $file = null;

    public static function error(\Throwable|string $e): void
    {
        $msg = $e instanceof \Throwable
            ? get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine()
            : $e;
        $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
        $file = self::$file ?? (APP_ROOT . '/storage/logs/app.log');
        @mkdir(dirname($file), 0775, true);
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, $line);
        }
    }
}

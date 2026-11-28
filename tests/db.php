<?php
declare(strict_types=1);

/**
 * DB settings for the test suites. Default: in-memory SQLite.
 *   TEST_DB=mysql TEST_DB_NAME=tgl_test TEST_DB_USER=tg TEST_DB_PASS=tgpass php tests/smoke.php
 * runs the very same suite against MariaDB (all tables in that database are dropped first!).
 * @return array<string,string>
 */
function testDb(): array
{
    if (getenv('TEST_DB') !== 'mysql') {
        return ['DB_PATH' => ':memory:'];
    }
    $env = [
        'DB_DRIVER' => 'mariadb', 'DB_HOST' => getenv('TEST_DB_HOST') ?: '127.0.0.1', 'DB_PORT' => getenv('TEST_DB_PORT') ?: '3306',
        'DB_NAME' => getenv('TEST_DB_NAME') ?: 'tgl_test', 'DB_USER' => getenv('TEST_DB_USER') ?: 'tg', 'DB_PASS' => getenv('TEST_DB_PASS') ?: '',
    ];
    $pdo = new PDO("mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};dbname={$env['DB_NAME']};charset=utf8mb4", $env['DB_USER'], $env['DB_PASS']);
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $pdo->exec("DROP TABLE `{$t}`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    return $env;
}

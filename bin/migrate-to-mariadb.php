<?php
declare(strict_types=1);

/**
 * One-time move of ALL data from the SQLite file to MariaDB/MySQL.
 *
 *   1. put the MariaDB connection in .env:  DB_HOST DB_PORT DB_NAME DB_USER DB_PASS   (DB_DRIVER can stay sqlite for now)
 *   2. php bin/migrate-to-mariadb.php --dry-run     → shows what would be copied
 *   3. php bin/migrate-to-mariadb.php               → creates the schema in MariaDB and copies every row (ids are kept)
 *   4. set DB_DRIVER=mariadb in .env                → the bot + mini app now work on MariaDB
 *
 * Options:  --from=path/to.sqlite   (default: DB_PATH)      --wipe   drop existing tables in the target first
 * The SQLite file is only read, never changed — keep it as a backup. Stop the webhook (or accept a short
 * pause) while it runs so no new rows are written to the old file in the meantime.
 */
require __DIR__ . '/../bootstrap.php';

use App\App;
use App\Core\Config;
use App\Core\Database;

$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) {
        $opts[$m[1]] = $m[2] ?? true;
    }
}
$dry = isset($opts['dry-run']);

$cfg = Config::load(APP_ROOT);
$srcPath = isset($opts['from']) ? (string)$opts['from'] : $cfg->path((string)$cfg->get('DB_PATH', 'storage/ledger.sqlite'));
if (!is_file($srcPath)) {
    fwrite(STDERR, "SQLite file not found: {$srcPath}\n");
    exit(1);
}
$src = new Database($srcPath);
$mysql = App::mysqlSettings($cfg);
echo "Source : {$srcPath}\nTarget : {$mysql['user']}@{$mysql['host']}:{$mysql['port']}/{$mysql['name']}\n";

try {
    $probe = new Database('', $mysql);
} catch (Throwable $e) {
    fwrite(STDERR, "Cannot connect to MariaDB: " . $e->getMessage() . "\nCheck DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASS in .env (the database must already exist).\n");
    exit(1);
}

$tables = array_column($src->all("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"), 'name');
$skip = ['schema_migrations', 'seen_updates'];   // schema state is rebuilt by the migrator; update ids are only a short-lived dedupe cache
$order = [
    'users', 'issuer_profiles', 'contacts', 'settlements', 'transactions', 'claims', 'invites', 'bindings',
    'plans', 'installments', 'organization_members', 'organization_invoices',
    'organization_invoice_items', 'account_reminders', 'browser_sessions', 'states', 'kv',
];
$tables = array_values(array_diff($tables, $skip));
usort($tables, static function ($a, $b) use ($order) {
    $ia = array_search($a, $order, true);
    $ib = array_search($b, $order, true);
    return ($ia === false ? 999 : $ia) <=> ($ib === false ? 999 : $ib) ?: strcmp($a, $b);
});

echo "\nRows in SQLite:\n";
$counts = [];
foreach ($tables as $t) {
    $counts[$t] = (int)$src->val("SELECT COUNT(*) FROM \"{$t}\"");
    printf("  %-14s %d\n", $t, $counts[$t]);
}
if ($dry) {
    echo "\nDry run — nothing written.\n";
    exit(0);
}

if (isset($opts['wipe'])) {
    $probe->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($probe->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $probe->pdo->exec("DROP TABLE `{$t}`");
    }
    $probe->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    echo "\nTarget tables dropped (--wipe).\n";
}

// Boot the app against MariaDB: it creates / upgrades the whole schema through the normal migrations.
$app = App::boot(APP_ROOT, ['DB_DRIVER' => 'mariadb']);
/** @var Database $dst */
$dst = $app->di->get(Database::class);
if (!$dst->isMysql()) {
    fwrite(STDERR, "Internal error: target is not MariaDB.\n");
    exit(1);
}
$copyColumns = [];
foreach ($tables as $t) {
    $srcCols = array_column($src->all("PRAGMA table_info(\"{$t}\")"), 'name');
    $dstCols = array_column($dst->all(
        'SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND EXTRA NOT LIKE ?',
        [$t, '%GENERATED%']
    ), 'c');
    if ($dstCols === []) {
        fwrite(STDERR, "Target schema is missing table `{$t}`. Add a MariaDB migration before copying data.\n");
        exit(1);
    }
    $missing = array_values(array_diff($srcCols, $dstCols));
    if ($missing !== []) {
        fwrite(STDERR, "Target table `{$t}` is missing source column(s): " . implode(', ', $missing)
            . ". Update the MariaDB migrations before copying data.\n");
        exit(1);
    }
    $copyColumns[$t] = $srcCols;
}
foreach ($tables as $t) {
    if ((int)$dst->val("SELECT COUNT(*) FROM `{$t}`") > 0) {
        fwrite(STDERR, "Target table `{$t}` is not empty. Use --wipe to start from a clean database (it drops ALL tables there).\n");
        exit(1);
    }
}

$dst->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
try {
    echo "\nCopying…\n";
    foreach ($tables as $t) {
        $cols = $copyColumns[$t];
        $colSql = implode(', ', array_map(static fn($c) => "`{$c}`", $cols));
        $one = '(' . implode(', ', array_fill(0, count($cols), '?')) . ')';
        $pk = in_array('id', $cols, true) ? ' ORDER BY id' : '';
        $offset = 0;
        $copied = 0;
        $batch = 200;
        $dst->transaction(function () use ($src, $dst, $t, $colSql, $one, $cols, $pk, $batch, &$copied): void {
            $offset = 0;
            while (true) {
                $rows = $src->all("SELECT " . implode(', ', array_map(static fn($c) => "\"{$c}\"", $cols)) . " FROM \"{$t}\"{$pk} LIMIT {$batch} OFFSET {$offset}");
                if ($rows === []) {
                    break;
                }
                $params = [];
                foreach ($rows as $r) {
                    foreach ($cols as $c) {
                        $params[] = $r[$c];
                    }
                }
                $dst->run("INSERT INTO `{$t}` ({$colSql}) VALUES " . implode(', ', array_fill(0, count($rows), $one)), $params);
                $copied += count($rows);
                $offset += $batch;
            }
        });
        printf("  %-14s %d rows\n", $t, $copied);
    }
} finally {
    $dst->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
}

// ---- verification: row counts + money checksums ------------------------------------------------------
echo "\nVerifying…\n";
$bad = 0;
foreach ($tables as $t) {
    $n = (int)$dst->val("SELECT COUNT(*) FROM `{$t}`");
    if ($n !== $counts[$t]) {
        echo "  ✘ {$t}: sqlite {$counts[$t]} ≠ mariadb {$n}\n";
        $bad++;
    }
}
foreach ([
    ['transactions', 'delta'],
    ['claims', 'amount'],
    ['installments', 'amount'],
    ['plans', 'total'],
    ['organization_invoices', 'subtotal'],
    ['organization_invoices', 'discount_total'],
    ['organization_invoices', 'total'],
    ['organization_invoice_items', 'quantity'],
    ['organization_invoice_items', 'unit_price'],
    ['organization_invoice_items', 'subtotal'],
    ['organization_invoice_items', 'discount_amount'],
    ['organization_invoice_items', 'total'],
] as [$t, $col]) {
    if (!in_array($t, $tables, true)) {
        continue;
    }
    $a = (string)$src->val("SELECT COALESCE(SUM({$col}), 0) FROM \"{$t}\"");
    $b = (string)$dst->val("SELECT COALESCE(SUM({$col}), 0) FROM `{$t}`");
    if ((int)$a !== (int)$b) {
        echo "  ✘ SUM({$t}.{$col}): sqlite {$a} ≠ mariadb {$b}\n";
        $bad++;
    }
}
if ($bad > 0) {
    fwrite(STDERR, "\nVerification FAILED ({$bad} problem(s)). Do not switch DB_DRIVER; fix and re-run with --wipe.\n");
    exit(2);
}
echo "  ✔ all row counts and money totals match\n\nDone. Now set  DB_DRIVER=mariadb  in .env — the bot and the mini app will use MariaDB from the next request.\n";

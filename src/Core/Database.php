<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

/**
 * Thin PDO wrapper (SQLite or MariaDB/MySQL) with nested transactions and after-commit hooks.
 * Application SQL is written once in the SQLite flavour; for MariaDB the few differing constructs
 * (INSERT OR IGNORE, ON CONFLICT ... DO UPDATE, ...) are translated in translate().
 */
final class Database
{
    public readonly PDO $pdo;
    private int $depth = 0;
    /** @var list<callable> */
    private array $afterCommit = [];

    public readonly string $driver;
    /** @var array<string,string> */
    private array $translated = [];

    /**
     * @param string $path SQLite file (or ':memory:'); ignored when $mysql is given
     * @param array{host:string,port?:int,name:string,user:string,pass:string,socket?:?string}|null $mysql
     */
    public function __construct(string $path, ?array $mysql = null)
    {
        if ($mysql !== null) {
            $this->driver = 'mysql';
            $dsn = isset($mysql['socket']) && $mysql['socket']
                ? "mysql:unix_socket={$mysql['socket']};dbname={$mysql['name']};charset=utf8mb4"
                : "mysql:host={$mysql['host']};port=" . ($mysql['port'] ?? 3306) . ";dbname={$mysql['name']};charset=utf8mb4";
            $this->pdo = new PDO($dsn, $mysql['user'], $mysql['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::MYSQL_ATTR_FOUND_ROWS => true,   // rowCount() = matched rows, same as SQLite
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, time_zone = '+00:00', "
                    . "sql_mode = 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES,NO_ENGINE_SUBSTITUTION'",
            ]);
            return;
        }
        $this->driver = 'sqlite';
        if ($path !== ':memory:') {
            @mkdir(dirname($path), 0775, true);
        }
        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        if ($path !== ':memory:') {
            $this->pdo->exec('PRAGMA journal_mode = WAL');
            $this->pdo->exec('PRAGMA synchronous = NORMAL');
        }
    }

    public function isMysql(): bool
    {
        return $this->driver === 'mysql';
    }

    /** SQLite-flavoured SQL → MariaDB. Unchanged for SQLite. */
    public function translate(string $sql): string
    {
        if ($this->driver !== 'mysql') {
            return $sql;
        }
        return $this->translated[$sql] ??= (function () use ($sql): string {
            $q = preg_replace(
                ['/\bINSERT OR IGNORE INTO\b/', '/\bINSERT OR REPLACE INTO\b/', '/\bUPDATE OR IGNORE\b/'],
                ['INSERT IGNORE INTO', 'REPLACE INTO', 'UPDATE IGNORE'],
                $sql
            );
            $q = preg_replace('/ON CONFLICT\s*\([^)]*\)\s*DO UPDATE SET/i', 'ON DUPLICATE KEY UPDATE', $q);
            return preg_replace('/\bexcluded\.(\w+)/', 'VALUES($1)', $q);
        })();
    }

    /** @param array<int|string, mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $st = $this->pdo->prepare($this->translate($sql));
        $st->execute($params);
        return $st;
    }

    /** @return list<array<string,mixed>> */
    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function val(string $sql, array $params = []): mixed
    {
        $v = $this->run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** Executes a write; returns affected rows. */
    public function exec(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /** Executes an INSERT; returns the new row id. */
    public function insert(string $sql, array $params = []): int
    {
        $this->run($sql, $params);
        return (int)$this->pdo->lastInsertId();
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    /** Run $fn after the outermost transaction commits (or immediately when none is open). */
    public function afterCommit(callable $fn): void
    {
        if ($this->depth === 0) {
            $fn();
            return;
        }
        $this->afterCommit[] = $fn;
    }

    /**
     * @template T
     * @param callable(self): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        if ($this->depth > 0) {
            $this->depth++;
            try {
                return $fn($this);
            } finally {
                $this->depth--;
            }
        }

        $this->pdo->exec($this->isMysql() ? 'START TRANSACTION' : 'BEGIN IMMEDIATE');
        $this->depth = 1;
        try {
            $result = $fn($this);
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            // PDO::inTransaction() does not see a raw "BEGIN", so always try; SQLite may already have rolled back.
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            $this->depth = 0;
            $this->afterCommit = [];
            throw $e;
        }
        $this->depth = 0;
        $hooks = $this->afterCommit;
        $this->afterCommit = [];
        foreach ($hooks as $hook) {
            try {
                $hook();
            } catch (\Throwable $e) {
                Logger::error($e);
            }
        }
        return $result;
    }
}

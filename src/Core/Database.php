<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

/** Thin PDO/SQLite wrapper with nested transactions and after-commit hooks. */
final class Database
{
    public readonly PDO $pdo;
    private int $depth = 0;
    /** @var list<callable> */
    private array $afterCommit = [];

    public function __construct(string $path)
    {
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

    /** @param array<int|string, mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $st = $this->pdo->prepare($sql);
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

        $this->pdo->exec('BEGIN IMMEDIATE');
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

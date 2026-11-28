<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Runs named migrations once. A migration is a SQL string, a callable(Database), or
 * ['sqlite' => sql, 'mysql' => sql] when the DDL differs between engines (a plain string = SQLite only
 * on SQLite; on MariaDB a migration without a 'mysql' entry is a bug and throws).
 */
final class Migrator
{
    public function __construct(private Database $db)
    {
    }

    /**
     * @param array<string, string|callable|array<string,string>> $migrations id => migration
     * @return list<string> ids applied in this run
     */
    public function run(array $migrations): array
    {
        $idType = $this->db->isMysql() ? 'VARCHAR(128)' : 'TEXT';
        $this->db->pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (id {$idType} PRIMARY KEY, applied_at BIGINT NOT NULL)");
        $done = array_column($this->db->all('SELECT id FROM schema_migrations'), 'id');
        $applied = [];
        foreach ($migrations as $id => $migration) {
            if (in_array($id, $done, true)) {
                continue;
            }
            $this->db->transaction(function (Database $db) use ($id, $migration): void {
                $this->apply($db, (string)$id, $migration);
                $db->run('INSERT INTO schema_migrations (id, applied_at) VALUES (?, ?)', [$id, time()]);
            });
            $applied[] = (string)$id;
        }
        return $applied;
    }

    private function apply(Database $db, string $id, string|callable|array $migration): void
    {
        if (is_array($migration)) {
            $migration = $migration[$db->driver] ?? throw new \LogicException("Migration {$id} has no {$db->driver} variant");
        }
        if (is_callable($migration)) {
            $migration($db);
            return;
        }
        if (!$db->isMysql()) {
            $db->pdo->exec($migration);
            return;
        }
        // PDO MySQL runs one statement per call (native prepares); DDL also commits implicitly.
        foreach (preg_split('/;\s*(?:\r?\n|$)/', $migration, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $stmt) {
            $stmt = trim(preg_replace('/^\s*--.*$/m', '', $stmt));
            if ($stmt !== '') {
                $db->pdo->exec($stmt);
            }
        }
    }
}

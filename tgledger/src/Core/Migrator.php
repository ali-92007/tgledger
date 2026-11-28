<?php
declare(strict_types=1);

namespace App\Core;

/** Runs named migrations once. A migration is a SQL string or a callable(Database). */
final class Migrator
{
    public function __construct(private Database $db)
    {
    }

    /**
     * @param array<string, string|callable> $migrations id => sql|callable
     * @return list<string> ids applied in this run
     */
    public function run(array $migrations): array
    {
        $this->db->pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (id TEXT PRIMARY KEY, applied_at INTEGER NOT NULL)');
        $done = array_column($this->db->all('SELECT id FROM schema_migrations'), 'id');
        $applied = [];
        foreach ($migrations as $id => $migration) {
            if (in_array($id, $done, true)) {
                continue;
            }
            $this->db->transaction(function (Database $db) use ($id, $migration): void {
                is_callable($migration) ? $migration($db) : $db->pdo->exec($migration);
                $db->run('INSERT INTO schema_migrations (id, applied_at) VALUES (?, ?)', [$id, time()]);
            });
            $applied[] = (string)$id;
        }
        return $applied;
    }
}

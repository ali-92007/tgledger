<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Synchronous event bus. Events emitted inside a DB transaction are delivered only after commit,
 * and a failing listener never breaks the emitter (it is logged).
 */
final class EventBus
{
    /** @var array<string, list<callable>> */
    private array $listeners = [];

    public function __construct(private Database $db)
    {
    }

    public function on(string $event, callable $listener): void
    {
        $this->listeners[$event][] = $listener;
    }

    /** @param array<string,mixed> $payload */
    public function emit(string $event, array $payload = []): void
    {
        $this->db->afterCommit(function () use ($event, $payload): void {
            foreach ($this->listeners[$event] ?? [] as $listener) {
                try {
                    $listener($payload);
                } catch (\Throwable $e) {
                    Logger::error($e);
                }
            }
        });
    }
}

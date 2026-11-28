<?php
declare(strict_types=1);

namespace App\Core;

/**
 * A feature module (Core ledger today; Invoice, Plans, MiniApp API... tomorrow).
 * Add it to App::modules() and it gets its own migrations, services, handlers and listeners.
 */
interface ModuleInterface
{
    public function name(): string;

    /** @return array<string, string|callable> unique-id => SQL or callable(Database) */
    public function migrations(): array;

    /** Register services in the container and handlers/commands in the router. */
    public function register(Container $di, Router $router): void;
}

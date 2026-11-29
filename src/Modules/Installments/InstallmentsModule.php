<?php
declare(strict_types=1);

namespace App\Modules\Installments;

use App\Api\ApiProviderInterface;
use App\Api\ApiRouter;
use App\Core\Container;
use App\Core\ModuleInterface;
use App\Core\Router;

/**
 * Installments: loans, cheques and debts split into dated parts, shared with a linked friend, with reminders.
 * (Its tables — plans, installments — are created by the Core migration core_003 so existing installs stay valid.)
 */
final class InstallmentsModule implements ModuleInterface, ApiProviderInterface
{
    public function name(): string
    {
        return 'installments';
    }

    public function migrations(): array
    {
        return [];
    }

    public function register(Container $di, Router $router): void
    {
        $handler = new InstallmentHandler($di);
        $di->set(InstallmentHandler::class, static fn() => $handler);
        $handler->register($router);
    }

    public function registerApi(ApiRouter $router, Container $di): void
    {
        (new InstallmentsApi($di))->register($router);
    }
}

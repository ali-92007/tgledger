<?php
declare(strict_types=1);

namespace App\Modules\Core;

use App\Api\ApiProviderInterface;
use App\Api\ApiRouter;
use App\Core\Config;
use App\Core\Container;
use App\Core\ModuleInterface;
use App\Core\Router;
use App\Repo\ClaimRepo;
use App\Repo\ContactRepo;
use App\Service\BotInfo;
use App\Service\LedgerService;

/** Personal ledger: people, add/sub, statements, export, friend sharing + claims, group binding. */
final class CoreModule implements ModuleInterface, ApiProviderInterface
{
    private const HANDLERS = [
        HomeHandler::class, PersonHandler::class, EntryHandler::class,
        StatementHandler::class, SettlementHandler::class, ShareHandler::class, GroupHandler::class,
        PersonalProfileHandler::class,
    ];

    public function name(): string
    {
        return 'core';
    }

    public function migrations(): array
    {
        return Schema::migrations();
    }

    public function registerApi(ApiRouter $router, Container $di): void
    {
        (new CoreApi($di))->register($router);
        (new TelegramAuthApi($di))->register($router);
    }

    public function register(Container $di, Router $router): void
    {
        $di->set(Menu::class, fn(Container $di) => new Menu(
            $di->get(LedgerService::class), $di->get(ClaimRepo::class), $di->get(ContactRepo::class),
            $di->get(Config::class), $di->get(BotInfo::class)
        ));

        foreach (self::HANDLERS as $class) {
            $di->set($class, static fn(Container $di) => new $class($di));
        }
        // Instantiate eagerly so each handler can register its routes and event listeners.
        foreach (self::HANDLERS as $class) {
            $di->get($class)->register($router);
        }
    }
}

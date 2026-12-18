<?php
declare(strict_types=1);

namespace App;

use App\Core\Config;
use App\Core\Container;
use App\Core\Database;
use App\Core\EventBus;
use App\Core\Logger;
use App\Core\Migrator;
use App\Core\ModuleInterface;
use App\Core\Router;
use App\Modules\Core\CoreModule;
use App\Repo\BindingRepo;
use App\Repo\BrowserSessionRepo;
use App\Repo\ClaimRepo;
use App\Repo\ContactRepo;
use App\Repo\InviteRepo;
use App\Repo\StateRepo;
use App\Repo\TransactionRepo;
use App\Repo\UserRepo;
use App\Service\AccessPolicy;
use App\Service\AccountReminderService;
use App\Service\BotInfo;
use App\Service\ClaimService;
use App\Service\ExportService;
use App\Service\LedgerService;
use App\Service\LinkService;
use App\Service\Notifier;
use App\Service\OrganizationInvoiceService;
use App\Support\Text;
use App\Support\UserError;
use App\Telegram\Api;
use App\Telegram\Ctx;

/**
 * Application kernel: wires services, runs module migrations, and pushes updates through the router.
 * To add a feature (invoices, plans, mini-app API) write a ModuleInterface and list it in modules().
 */
final class App
{
    /** @var list<ModuleInterface> */
    private array $modules = [];

    private function __construct(public readonly Container $di, public readonly Router $router)
    {
    }

    /** Register new modules here. */
    private static function modules(): array
    {
        return [
            new CoreModule(),
            new \App\Modules\Installments\InstallmentsModule(),
            // new \App\Modules\Invoice\InvoiceModule(),
        ];
    }

    /** @param array<string,string> $env overrides for .env (tests) */
    public static function boot(string $root, array $env = [], ?Api $api = null): self
    {
        $cfg = Config::load($root, $env);
        $di = new Container();
        $router = new Router();

        $di->set(Config::class, fn() => $cfg);
        $di->set(Database::class, fn() => self::database($cfg));
        $di->set(Api::class, fn() => $api ?? new Api(
            (string)$cfg->get('BOT_TOKEN', ''),
            (string)$cfg->get('TELEGRAM_API_BASE_URL', Api::DEFAULT_BASE_URL)
        ));
        $di->set(EventBus::class, fn(Container $d) => new EventBus($d->get(Database::class)));

        $di->set(UserRepo::class, fn(Container $d) => new UserRepo($d->get(Database::class)));
        $di->set(BrowserSessionRepo::class, fn(Container $d) => new BrowserSessionRepo($d->get(Database::class)));
        $di->set(ContactRepo::class, fn(Container $d) => new ContactRepo($d->get(Database::class)));
        $di->set(\App\Repo\IssuerProfileRepo::class, fn(Container $d) => new \App\Repo\IssuerProfileRepo($d->get(Database::class)));
        $di->set(TransactionRepo::class, fn(Container $d) => new TransactionRepo($d->get(Database::class)));
        $di->set(\App\Repo\SettlementRepo::class, fn(Container $d) => new \App\Repo\SettlementRepo($d->get(Database::class)));
        $di->set(StateRepo::class, fn(Container $d) => new StateRepo($d->get(Database::class)));
        $di->set(BindingRepo::class, fn(Container $d) => new BindingRepo($d->get(Database::class)));
        $di->set(ClaimRepo::class, fn(Container $d) => new ClaimRepo($d->get(Database::class)));
        $di->set(InviteRepo::class, fn(Container $d) => new InviteRepo($d->get(Database::class)));

        $di->set(LedgerService::class, fn(Container $d) => new LedgerService(
            $d->get(ContactRepo::class), $d->get(TransactionRepo::class), $d->get(EventBus::class)));
        $di->set(\App\Service\SettlementService::class, fn(Container $d) => new \App\Service\SettlementService(
            $d->get(Database::class), $d->get(ContactRepo::class), $d->get(TransactionRepo::class),
            $d->get(\App\Repo\SettlementRepo::class), $d->get(EventBus::class)));
        $di->set(\App\Repo\PlanRepo::class, fn(Container $d) => new \App\Repo\PlanRepo($d->get(Database::class)));
        $di->set(\App\Service\PlanService::class, fn(Container $d) => new \App\Service\PlanService(
            $d->get(Database::class), $d->get(\App\Repo\PlanRepo::class), $d->get(ContactRepo::class),
            $d->get(LedgerService::class), $d->get(TransactionRepo::class), $d->get(EventBus::class)));
        $di->set(\App\Service\ReminderService::class, fn(Container $d) => new \App\Service\ReminderService(
            $d->get(\App\Repo\PlanRepo::class), $d->get(Notifier::class), $d->get(UserRepo::class), $cfg));
        $di->set(ClaimService::class, fn(Container $d) => new ClaimService(
            $d->get(Database::class), $d->get(ClaimRepo::class), $d->get(ContactRepo::class),
            $d->get(LedgerService::class), $d->get(EventBus::class)));
        $di->set(LinkService::class, fn(Container $d) => new LinkService(
            $d->get(Database::class), $d->get(InviteRepo::class), $d->get(ContactRepo::class), $d->get(UserRepo::class)));
        $di->set(ExportService::class, fn(Container $d) => new ExportService(
            $d->get(TransactionRepo::class),
            $d->get(ContactRepo::class),
            $cfg->path('storage/exports'),
            $d->get(\App\Repo\SettlementRepo::class),
            null,
            self::fontPath($cfg)
        ));
        $di->set(Notifier::class, fn(Container $d) => new Notifier($d->get(Api::class), $d->get(UserRepo::class)));
        $di->set(AccountReminderService::class, fn(Container $d) => new AccountReminderService(
            $d->get(Database::class),
            $d->get(ContactRepo::class),
            $d->get(LedgerService::class),
            $d->get(UserRepo::class),
            $d->get(Notifier::class)
        ));
        $di->set(OrganizationInvoiceService::class, fn(Container $d) => new OrganizationInvoiceService(
            $d->get(Database::class),
            $d->get(ContactRepo::class),
            $d->get(TransactionRepo::class),
            $d->get(\App\Repo\IssuerProfileRepo::class),
            $d->get(LedgerService::class),
            $d->get(UserRepo::class),
            $d->get(Notifier::class),
            $cfg->path('storage/invoices'),
            self::fontPath($cfg)
        ));
        $di->set(BotInfo::class, fn(Container $d) => new BotInfo($cfg, $d->get(Database::class), $d->get(Api::class)));
        $di->set(AccessPolicy::class, fn() => new AccessPolicy($cfg));

        $app = new self($di, $router);
        $app->modules = self::modules();

        $migrations = [];
        foreach ($app->modules as $m) {
            $migrations += $m->migrations();
        }
        (new Migrator($di->get(Database::class)))->run($migrations);

        foreach ($app->modules as $m) {
            $m->register($di, $router);
        }
        return $app;
    }

    /** DB_DRIVER=sqlite (default) or mariadb/mysql with DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS[, DB_SOCKET]. */
    public static function database(Config $cfg): Database
    {
        if (in_array(strtolower((string)$cfg->get('DB_DRIVER', 'sqlite')), ['mysql', 'mariadb'], true)) {
            return new Database('', self::mysqlSettings($cfg));
        }
        return new Database($cfg->path((string)$cfg->get('DB_PATH', 'storage/ledger.sqlite')));
    }

    private static function fontPath(Config $cfg): ?string
    {
        $path = trim((string)$cfg->get('BTITR_FONT_PATH', ''));
        return $path === '' ? null : $cfg->path($path);
    }

    /** @return array{host:string,port:int,name:string,user:string,pass:string,socket:?string} */
    public static function mysqlSettings(Config $cfg): array
    {
        return [
            'host' => (string)$cfg->get('DB_HOST', '127.0.0.1'),
            'port' => (int)$cfg->get('DB_PORT', '3306'),
            'name' => (string)$cfg->get('DB_NAME', 'tgledger'),
            'user' => (string)$cfg->get('DB_USER', 'root'),
            'pass' => (string)$cfg->get('DB_PASS', ''),
            'socket' => $cfg->get('DB_SOCKET'),
        ];
    }

    /** Mini-app API kernel; every module implementing ApiProviderInterface contributes routes. */
    public function api(): \App\Api\Kernel
    {
        $router = new \App\Api\ApiRouter();
        foreach ($this->modules as $m) {
            if ($m instanceof \App\Api\ApiProviderInterface) {
                $m->registerApi($router, $this->di);
            }
        }
        return new \App\Api\Kernel($this->di, $router);
    }

    public function config(): Config
    {
        return $this->di->get(Config::class);
    }

    /** @param array<string,mixed> $update raw Telegram update */
    public function handle(array $update): void
    {
        $db = $this->di->get(Database::class);

        // Telegram retries slow webhooks: never process the same update twice (this is money).
        $uid = (int)($update['update_id'] ?? 0);
        if ($uid > 0) {
            if ($db->exec('INSERT OR IGNORE INTO seen_updates (update_id) VALUES (?)', [$uid]) === 0) {
                return;
            }
            if ($uid % 200 === 0) {
                $db->exec('DELETE FROM seen_updates WHERE update_id < ?', [$uid - 20000]);
            }
        }

        // Group → supergroup upgrade changes the chat id.
        if (isset($update['message']['migrate_to_chat_id'], $update['message']['chat']['id'])) {
            $this->di->get(BindingRepo::class)->migrateChat((int)$update['message']['chat']['id'], (int)$update['message']['migrate_to_chat_id']);
            return;
        }

        $api = $this->di->get(Api::class);
        $username = (isset($update['message']['text']) && str_contains((string)$update['message']['text'], '@'))
            ? $this->di->get(BotInfo::class)->username() : '';
        $c = Ctx::fromUpdate($update, $api, $this->di, $username);
        if ($c === null) {
            return;
        }

        try {
            $c->user = $this->di->get(UserRepo::class)->touch($c->from);
            if ($c->isPrivate && $c->kind === 'message') {
                $this->di->get(UserRepo::class)->setStarted($c->userId, true);
            }
            if (!$this->di->get(AccessPolicy::class)->allows($c->user, $c)) {
                if ($c->isPrivate) {
                    $c->reply('🔒 این ربات خصوصی است.');
                }
                return;
            }
            if ($c->isGroup && $c->kind === 'message' && !$this->groupAllows($c)) {
                return;
            }
            $this->router->dispatch($c);
        } catch (UserError $e) {
            $c->kind === 'callback' ? $c->answer($e->getMessage(), true) : $c->reply('⚠️ ' . Text::e($e->getMessage()));
        } catch (\Throwable $e) {
            Logger::error($e);
            try {
                $c->kind === 'callback' ? $c->answer('خطای داخلی؛ دوباره تلاش کن', true) : $c->reply('❌ خطای داخلی. دوباره تلاش کن.');
            } catch (\Throwable) {
            }
        } finally {
            try {
                $c->answer(); // stops the button spinner when a handler did not answer
            } catch (\Throwable) {
            }
        }
    }

    /** In groups only members who activated the bot in this topic are served. */
    private function groupAllows(Ctx $c): bool
    {
        $bindings = $this->di->get(BindingRepo::class);
        if ($bindings->has($c->userId, $c->chatId, $c->threadId)) {
            return true;
        }
        if (in_array($c->cmd, ['setgroup', 'start', 'help'], true)) {
            return true;
        }
        if ($c->cmd !== null && !$c->foreignCommand && $this->router->hasCommand($c->cmd) && $bindings->anyInThread($c->chatId, $c->threadId)) {
            $c->reply('⚠️ برای استفاده از دفتر خودت داخل همین تاپیک اول <code>/setgroup</code> بزن.');
        }
        return false;
    }
}

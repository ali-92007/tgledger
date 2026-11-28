<?php
declare(strict_types=1);

namespace App\Modules\Core;

use App\Core\Container;
use App\Core\Router;
use App\Repo\BindingRepo;
use App\Repo\ClaimRepo;
use App\Repo\ContactRepo;
use App\Repo\UserRepo;
use App\Service\BotInfo;
use App\Service\ClaimService;
use App\Service\ExportService;
use App\Service\LedgerService;
use App\Service\LinkService;
use App\Service\Notifier;
use App\Telegram\Ctx;
use App\Telegram\Kb;
use App\Support\Text;

abstract class BaseHandler
{
    public function __construct(protected Container $di)
    {
    }

    abstract public function register(Router $r): void;

    protected function users(): UserRepo { return $this->di->get(UserRepo::class); }
    protected function contacts(): ContactRepo { return $this->di->get(ContactRepo::class); }
    protected function bindings(): BindingRepo { return $this->di->get(BindingRepo::class); }
    protected function claimRepo(): ClaimRepo { return $this->di->get(ClaimRepo::class); }
    protected function ledger(): LedgerService { return $this->di->get(LedgerService::class); }
    protected function claims(): ClaimService { return $this->di->get(ClaimService::class); }
    protected function links(): LinkService { return $this->di->get(LinkService::class); }
    protected function exports(): ExportService { return $this->di->get(ExportService::class); }
    protected function notifier(): Notifier { return $this->di->get(Notifier::class); }
    protected function bot(): BotInfo { return $this->di->get(BotInfo::class); }
    protected function menu(): Menu { return $this->di->get(Menu::class); }

    /**
     * Resolve a typed name to exactly one contact, or explain why not (and return null).
     * Several matches → buttons using $pickCallback ("prefix" → "prefix:<id>").
     * @return array<string,mixed>|null
     */
    protected function resolveContact(Ctx $c, string $query, string $pickCallback): ?array
    {
        $matches = $this->contacts()->search($c->userId, $query);
        if (count($matches) === 1) {
            return $matches[0];
        }
        if ($matches === []) {
            $c->reply('👤 «' . Text::e($query) . '» را پیدا نکردم. با <code>/person add نام</code> بساز یا /person را بزن.');
            return null;
        }
        $btns = [];
        foreach (array_slice($matches, 0, 8) as $m) {
            $btns[] = Kb::btn('👤 ' . $m['name'], $pickCallback . ':' . $m['id']);
        }
        $c->reply('چند نفر شبیه این هستند؛ کدام؟', Kb::inline(Kb::grid($btns, 2)));
        return null;
    }
}

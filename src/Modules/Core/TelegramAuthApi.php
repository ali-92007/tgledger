<?php
declare(strict_types=1);

namespace App\Modules\Core;

use App\Api\ApiContext;
use App\Api\ApiException;
use App\Api\ApiRouter;
use App\Api\Response;
use App\Api\TelegramLogin;
use App\Core\Config;
use App\Core\Container;
use App\Repo\BrowserSessionRepo;
use App\Repo\UserRepo;
use App\Service\AccessPolicy;
use App\Service\BotInfo;

/** Browser login using Telegram's signed Login Widget response. */
final class TelegramAuthApi
{
    private const COOKIE = 'tgledger_session';
    private const SESSION_LIFETIME = 604800;

    public function __construct(private Container $di)
    {
    }

    public function register(ApiRouter $router): void
    {
        $router->publicGet('/auth/config', [$this, 'config']);
        $router->publicPost('/auth/telegram', [$this, 'login']);
        $router->post('/auth/logout', [$this, 'logout']);
    }

    public function config(ApiContext $c): array
    {
        return ['bot_username' => $this->di->get(BotInfo::class)->username()];
    }

    public function login(ApiContext $c): Response
    {
        $cfg = $this->di->get(Config::class);
        $telegramUser = TelegramLogin::validate($c->body, (string)$cfg->get('BOT_TOKEN', ''));
        $user = $this->di->get(UserRepo::class)->touch($telegramUser);
        if (!$this->di->get(AccessPolicy::class)->allowsUser($user)) {
            throw new ApiException('دسترسی به این ربات خصوصی است.', 403);
        }

        $token = $this->di->get(BrowserSessionRepo::class)->create((int)$user['id']);
        $cookie = self::COOKIE . '=' . $token
            . '; Path=/; Max-Age=' . self::SESSION_LIFETIME
            . '; HttpOnly; Secure; SameSite=Lax';
        return new Response(200, ['ok' => true], ['Set-Cookie' => $cookie]);
    }

    public function logout(ApiContext $c): Response
    {
        if ($c->sessionHash !== null) {
            $this->di->get(BrowserSessionRepo::class)->revoke($c->sessionHash);
        }
        return new Response(200, ['ok' => true], [
            'Set-Cookie' => self::COOKIE . '=; Path=/; Max-Age=0; HttpOnly; Secure; SameSite=Lax',
        ]);
    }
}

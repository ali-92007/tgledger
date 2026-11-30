<?php
declare(strict_types=1);

namespace App\Api;

use App\Core\Config;
use App\Core\Container;
use App\Core\Logger;
use App\Repo\BrowserSessionRepo;
use App\Repo\UserRepo;
use App\Service\AccessPolicy;
use App\Support\UserError;

/**
 * HTTP-agnostic API kernel: authenticate (Telegram initData) → route → JSON.
 * public/api.php adapts PHP's globals to handle(); tests call handle() directly.
 */
final class Kernel
{
    private const MAX_BODY = 768 * 1024;

    public function __construct(private Container $di, private ApiRouter $router)
    {
    }

    /**
     * @param array<string,string> $headers
     * @param array<string,mixed> $query
     */
    public function handle(string $method, string $path, array $headers, array $query, string $body): Response
    {
        $res = $this->dispatch(strtoupper($method), '/' . trim($path, '/'), array_change_key_case($headers, CASE_LOWER), $query, $body);
        $res->headers += [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
        return $res;
    }

    /** @param array<string,string> $h */
    private function dispatch(string $method, string $path, array $h, array $query, string $body): Response
    {
        if ($method === 'OPTIONS') {
            return new Response(204);
        }
        try {
            $match = $this->router->match($method, $path);
            if ($match === null) {
                throw new ApiException('مسیر پیدا نشد.', 404);
            }
            if ($match === 'method') {
                throw new ApiException('متد مجاز نیست.', 405);
            }
            if (strlen($body) > self::MAX_BODY) {
                throw new ApiException('درخواست خیلی بزرگ است.', 413);
            }
            $data = [];
            if ($body !== '') {
                $data = json_decode($body, true);
                if (!is_array($data)) {
                    throw new ApiException('بدنه‌ی درخواست JSON معتبر نیست.', 400);
                }
            }

            [$handler, $params, $public] = $match;
            $auth = $public ? ['user' => [], 'session_hash' => null] : $this->authenticate($h, $query);
            $out = $handler(new ApiContext($auth['user'], $params, $query, $data, $auth['session_hash']));
            return $out instanceof Response ? $out : new Response(200, $out);
        } catch (ApiException $e) {
            return new Response($e->status, ['error' => $e->getMessage()]);
        } catch (UserError $e) {
            return new Response(422, ['error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Logger::error($e);
            return new Response(500, ['error' => 'خطای داخلی سرور.']);
        }
    }

    /**
     * @param array<string,string> $h lower-cased headers
     * @return array{user:array<string,mixed>,session_hash:?string}
     */
    private function authenticate(array $h, array $query = []): array
    {
        $cfg = $this->di->get(Config::class);
        $from = null;
        $sessionHash = null;

        // Local development only: set API_DEV_TOKEN in .env, then send  X-Dev-Auth: <token>:<telegramUserId>
        $devToken = (string)$cfg->get('API_DEV_TOKEN', '');
        $dev = (string)($h['x-dev-auth'] ?? '');
        if ($devToken !== '' && $dev !== '' && str_contains($dev, ':')) {
            [$tok, $id] = explode(':', $dev, 2);
            if (hash_equals($devToken, $tok) && ctype_digit($id)) {
                $from = ['id' => (int)$id, 'first_name' => 'Dev ' . $id];
            }
        }

        if ($from === null) {
            // X-Init-Data is preferred (some shared hosts strip Authorization); "Authorization: tma <data>" also works.
            $raw = (string)($h['x-init-data'] ?? '');
            if ($raw === '' && isset($h['authorization']) && str_starts_with($h['authorization'], 'tma ')) {
                $raw = substr($h['authorization'], 4);
            }
            if ($raw === '' && isset($query['_tma']) && is_string($query['_tma'])) {
                $raw = $query['_tma'];   // last resort when the host strips custom headers
            }
            if ($raw !== '') {
                $from = InitData::validate($raw, (string)$cfg->get('BOT_TOKEN', ''));
            } else {
                preg_match('/(?:^|;\s*)tgledger_session=([a-f0-9]{64})(?:;|$)/', (string)($h['cookie'] ?? ''), $cookie);
                $token = $cookie[1] ?? '';
                $userId = $token !== '' ? $this->di->get(BrowserSessionRepo::class)->userId($token) : null;
                if ($userId === null) {
                    throw new ApiException('برای استفاده وارد حساب تلگرام شو.', 401);
                }
                $sessionHash = hash('sha256', $token);
                $from = $this->di->get(UserRepo::class)->find($userId);
            }
        }

        $user = $sessionHash !== null ? $from : $this->di->get(UserRepo::class)->touch($from);
        if (!$this->di->get(AccessPolicy::class)->allowsUser($user)) {
            throw new ApiException('دسترسی به این ربات خصوصی است.', 403);
        }
        return ['user' => $user, 'session_hash' => $sessionHash];
    }
}

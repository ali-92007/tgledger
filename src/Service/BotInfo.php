<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\Config;
use App\Core\Database;
use App\Telegram\Api;

/** Bot username (from .env or cached getMe). */
final class BotInfo
{
    private ?string $username = null;

    public function __construct(private Config $config, private Database $db, private Api $api)
    {
    }

    public function username(): string
    {
        if ($this->username !== null) {
            return $this->username;
        }
        $u = $this->config->get('BOT_USERNAME');
        if ($u === null) {
            $u = $this->db->val("SELECT v FROM kv WHERE k = 'bot_username'");
            if ($u === null) {
                $me = (array)$this->api->call('getMe');
                $u = (string)($me['username'] ?? '');
                if ($u !== '') {
                    $this->db->exec("INSERT OR REPLACE INTO kv (k, v) VALUES ('bot_username', ?)", [$u]);
                }
            }
        }
        return $this->username = ltrim((string)$u, '@');
    }

    public function link(string $startParam = ''): string
    {
        return 'https://t.me/' . $this->username() . ($startParam !== '' ? '?start=' . $startParam : '');
    }

    public function groupLink(): string
    {
        return 'https://t.me/' . $this->username() . '?startgroup=setup';
    }
}

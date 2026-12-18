<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\Config;
use App\Telegram\Ctx;

/**
 * Who may use the bot. ALLOWED_USERS empty = everyone.
 * Invited friends and admins are always allowed. The future "paid plans" module can extend this
 * (check users.plan / plan_expires_at here).
 */
final class AccessPolicy
{
    public function __construct(private Config $config)
    {
    }

    /** @param array<string,mixed> $user */
    public function allows(array $user, Ctx $c): bool
    {
        return $this->allowsUser($user)
            || ($c->cmd === 'start' && str_starts_with($c->args, 'i_'))
            || ($c->kind === 'callback' && $c->isPrivate
                && preg_match('/^(?:l:(?:acc|no):[a-f0-9]{16}|m:profile)$/D', (string)$c->data) === 1);
    }

    /** Channel-independent check (also used by the mini-app API). @param array<string,mixed> $user */
    public function allowsUser(array $user): bool
    {
        $allowed = $this->config->ints('ALLOWED_USERS');
        if ($allowed === []) {
            return true;
        }
        $id = (int)$user['id'];
        return in_array($id, $allowed, true) || in_array($id, $this->config->ints('ADMIN_IDS'), true) || !empty($user['invited']);
    }
}

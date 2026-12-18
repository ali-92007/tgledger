<?php
declare(strict_types=1);

namespace App\Repo;

use App\Core\Database;
use App\Support\Text;
use App\Support\UserError;

final class UserRepo
{
    public function __construct(private Database $db)
    {
    }

    /** Create or refresh a user from a Telegram "from" object. @return array<string,mixed> */
    public function touch(array $from): array
    {
        $id = (int)$from['id'];
        $this->db->run(
            'INSERT INTO users (id, first_name, last_name, username, created_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(id) DO UPDATE SET first_name = excluded.first_name,
                last_name = excluded.last_name, username = excluded.username',
            [$id, $from['first_name'] ?? '', $from['last_name'] ?? '', $from['username'] ?? null, time()]
        );
        return $this->find($id);
    }

    /** @return array<string,mixed> */
    public function find(int $id): array
    {
        return $this->db->one('SELECT * FROM users WHERE id = ?', [$id]) ?? throw new \LogicException("user {$id}");
    }

    public function setStarted(int $id, bool $started): void
    {
        $this->db->exec('UPDATE users SET started = ? WHERE id = ?', [(int)$started, $id]);
    }

    public function setOnboarded(int $id): void
    {
        $this->db->exec('UPDATE users SET onboarded = 1 WHERE id = ?', [$id]);
    }

    public function markInvited(int $id): void
    {
        $this->db->exec('UPDATE users SET invited = 1 WHERE id = ?', [$id]);
    }

    public function setProfileName(int $id, string $name): void
    {
        $name = Text::squash($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new UserError('نام و نام خانوادگی باید بین ۱ تا ۱۰۰ نویسه باشد.');
        }
        $this->db->exec('UPDATE users SET profile_name = ? WHERE id = ?', [$name, $id]);
    }

    public function setProfilePhone(int $id, string $phone): void
    {
        $phone = Text::squash($phone);
        if (mb_strlen($phone) > 50) {
            throw new UserError('شماره تلفن حداکثر ۵۰ نویسه باشد.');
        }
        $this->db->exec('UPDATE users SET profile_phone = ? WHERE id = ?', [$phone === '' ? null : $phone, $id]);
    }

    public function setProfileAddress(int $id, string $address): void
    {
        $address = trim(str_replace(["\r\n", "\r"], "\n", $address));
        if (mb_strlen($address) > 1000) {
            throw new UserError('نشانی حداکثر ۱۰۰۰ نویسه باشد.');
        }
        $this->db->exec('UPDATE users SET profile_address = ? WHERE id = ?', [$address === '' ? null : $address, $id]);
    }

    /** @param array<string,mixed> $u */
    public static function displayName(array $u): string
    {
        if (trim((string)($u['profile_name'] ?? '')) !== '') {
            return (string)$u['profile_name'];
        }
        $n = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
        if ($n !== '') {
            return $n;
        }
        return !empty($u['username']) ? '@' . $u['username'] : (string)$u['id'];
    }
}

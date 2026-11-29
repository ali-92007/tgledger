<?php
declare(strict_types=1);

namespace App\Api;

/** Validates the signed user object returned by Telegram Login Widget. */
final class TelegramLogin
{
    /**
     * @param array<string,mixed> $data
     * @return array{id:int,first_name:string,last_name:string,username:?string}
     */
    public static function validate(array $data, string $botToken, int $maxAge = 300, ?int $now = null): array
    {
        $hash = strtolower((string)($data['hash'] ?? ''));
        if ($botToken === '' || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
            throw new ApiException('اطلاعات ورود تلگرام معتبر نیست.', 401);
        }

        $check = [];
        foreach ($data as $key => $value) {
            if ($key === 'hash') {
                continue;
            }
            if (!is_string($key) || !is_scalar($value)) {
                throw new ApiException('اطلاعات ورود تلگرام معتبر نیست.', 401);
            }
            $check[$key] = (string)$value;
        }
        ksort($check, SORT_STRING);
        $lines = [];
        foreach ($check as $key => $value) {
            $lines[] = $key . '=' . $value;
        }

        $secret = hash('sha256', $botToken, true);
        $expected = hash_hmac('sha256', implode("\n", $lines), $secret);
        if (!hash_equals($expected, $hash)) {
            throw new ApiException('اعتبارسنجی ورود تلگرام ناموفق بود.', 401);
        }

        $id = (string)($data['id'] ?? '');
        $authDate = (string)($data['auth_date'] ?? '');
        $timestamp = ctype_digit($authDate) ? (int)$authDate : 0;
        $current = $now ?? time();
        if (!ctype_digit($id) || (int)$id < 1 || $timestamp < $current - $maxAge || $timestamp > $current + 30) {
            throw new ApiException('درخواست ورود تلگرام منقضی یا نامعتبر است؛ دوباره تلاش کن.', 401);
        }

        $firstName = trim((string)($data['first_name'] ?? ''));
        if ($firstName === '') {
            throw new ApiException('نام کاربر در اطلاعات تلگرام وجود ندارد.', 401);
        }
        $username = trim((string)($data['username'] ?? ''));

        return [
            'id' => (int)$id,
            'first_name' => $firstName,
            'last_name' => trim((string)($data['last_name'] ?? '')),
            'username' => $username !== '' ? $username : null,
        ];
    }
}

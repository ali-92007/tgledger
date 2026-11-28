<?php
declare(strict_types=1);

namespace App\Api;

/**
 * Telegram Mini App `initData` validation (https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app).
 * The signature proves the user id came from Telegram for THIS bot, so no login/session is needed.
 */
final class InitData
{
    /**
     * @return array<string,mixed> the Telegram "user" object
     * @throws ApiException 401 when missing, forged or too old
     */
    public static function validate(string $raw, string $botToken, int $maxAge = 86400, ?int $now = null): array
    {
        if ($raw === '' || $botToken === '') {
            throw new ApiException('نیاز به ورود از داخل تلگرام است.', 401);
        }
        parse_str($raw, $p);
        $hash = (string)($p['hash'] ?? '');
        unset($p['hash']);
        if ($hash === '' || !hash_equals(self::hash($p, $botToken), $hash)) {
            throw new ApiException('اعتبارسنجی تلگرام ناموفق بود.', 401);
        }
        if (($now ?? time()) - (int)($p['auth_date'] ?? 0) > $maxAge) {
            throw new ApiException('نشست منقضی شده؛ مینی‌اپ را دوباره باز کن.', 401);
        }
        $user = json_decode((string)($p['user'] ?? ''), true);
        if (!is_array($user) || !isset($user['id'])) {
            throw new ApiException('کاربر نامعتبر است.', 401);
        }
        return $user;
    }

    /** Build a signed initData string (used by tests and local tooling). @param array<string,mixed> $fields */
    public static function sign(array $fields, string $botToken): string
    {
        foreach ($fields as $k => $v) {
            if (is_array($v)) {
                $fields[$k] = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        $fields['hash'] = self::hash($fields, $botToken);
        return http_build_query($fields);
    }

    /** @param array<string,mixed> $fields without "hash" */
    private static function hash(array $fields, string $botToken): string
    {
        ksort($fields);
        $lines = [];
        foreach ($fields as $k => $v) {
            $lines[] = $k . '=' . $v;
        }
        $secret = hash_hmac('sha256', $botToken, 'WebAppData', true);
        return hash_hmac('sha256', implode("\n", $lines), $secret);
    }
}

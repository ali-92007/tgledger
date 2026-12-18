<?php
declare(strict_types=1);

namespace App\Telegram;

/** Minimal Telegram Bot API client (curl). Subclass/override call() in tests. */
class Api
{
    public const DEFAULT_BASE_URL = 'https://telegram-vercel-reverse-proxy-two.vercel.app';

    public function __construct(
        private string $token,
        private string $base = self::DEFAULT_BASE_URL
    ) {
    }

    /**
     * @param array<string,mixed> $params arrays are JSON-encoded, CURLFile uploads supported
     */
    public function call(string $method, array $params = []): mixed
    {
        foreach ($params as $k => $v) {
            if ($v === null) {
                unset($params[$k]);
            } elseif (is_bool($v)) {
                $params[$k] = $v ? 'true' : 'false';
            } elseif (is_array($v)) {
                $params[$k] = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        $ch = curl_init("{$this->base}/bot{$this->token}/{$method}");
        $timeout = $method === 'getUpdates' ? ((int)($params['timeout'] ?? 0)) + 15 : 30;
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $params,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new TelegramException("Network error: {$err}");
        }
        curl_close($ch);

        $json = json_decode((string)$body, true);
        if (!is_array($json) || !($json['ok'] ?? false)) {
            throw new TelegramException(
                (string)($json['description'] ?? 'Bad response'),
                (int)($json['error_code'] ?? 0),
                isset($json['parameters']['retry_after']) ? (int)$json['parameters']['retry_after'] : null
            );
        }
        return $json['result'];
    }
}

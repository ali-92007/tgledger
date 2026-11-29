<?php
declare(strict_types=1);

namespace App\Api;

/** What a route handler gets: the authenticated user plus request data. */
final class ApiContext
{
    /**
     * @param array<string,mixed> $user   users row
     * @param array<string,string> $params path params ({id})
     * @param array<string,mixed> $query
     * @param array<string,mixed> $body   decoded JSON body
     */
    public function __construct(
        public readonly array $user,
        public readonly array $params,
        public readonly array $query,
        public readonly array $body,
        public readonly ?string $sessionHash = null
    ) {
    }

    public function userId(): int
    {
        return (int)$this->user['id'];
    }

    public function id(string $name = 'id'): int
    {
        return (int)($this->params[$name] ?? 0);
    }

    public function int(string $key, int $default = 0, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): int
    {
        $v = $this->query[$key] ?? $this->body[$key] ?? $default;
        return min($max, max($min, (int)$v));
    }

    public function str(string $key, string $default = ''): string
    {
        $v = $this->body[$key] ?? $this->query[$key] ?? $default;
        return is_scalar($v) ? trim((string)$v) : $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->body) || array_key_exists($key, $this->query);
    }
}

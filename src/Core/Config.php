<?php
declare(strict_types=1);

namespace App\Core;

final class Config
{
    /** @param array<string,string> $values */
    public function __construct(private array $values, private string $root)
    {
    }

    /** @param array<string,string> $overrides */
    public static function load(string $root, array $overrides = []): self
    {
        $values = [];
        $file = $root . '/.env';
        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $values[trim($k)] = trim(trim($v), "\"'");
            }
        }
        return new self(array_merge($values, $overrides), $root);
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $v = $this->values[$key] ?? getenv($key);
        return ($v === false || $v === null || $v === '') ? $default : (string)$v;
    }

    /** @return list<int> */
    public function ints(string $key): array
    {
        $raw = (string)$this->get($key, '');
        $out = [];
        foreach (preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $p) {
            if (ctype_digit($p)) {
                $out[] = (int)$p;
            }
        }
        return $out;
    }

    public function root(): string
    {
        return $this->root;
    }

    public function path(string $relative): string
    {
        if ($relative === ':memory:' || str_starts_with($relative, '/')) {
            return $relative;
        }
        return $this->root . '/' . ltrim($relative, '/');
    }
}

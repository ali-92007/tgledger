<?php
declare(strict_types=1);

namespace App\Support;

final class Text
{
    public static function e(?string $s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function clip(string $s, int $max): string
    {
        return mb_strlen($s) <= $max ? $s : mb_substr($s, 0, $max - 1) . '…';
    }

    public static function squash(string $s): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $s));
    }
}

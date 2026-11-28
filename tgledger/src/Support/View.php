<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Text rendering shared by handlers (and later by the mini-app / invoice module).
 * Sign convention everywhere: balance > 0  ⇒  the contact owes the ledger owner.
 */
final class View
{
    public static function amount(int $n): string
    {
        return Money::format($n) . ' تومان';
    }

    /** Ledger-owner perspective. */
    public static function ownerBalance(string $name, int $b): string
    {
        $n = '<b>' . Text::e($name) . '</b>';
        return match (true) {
            $b > 0 => "💰 {$n} به تو <b>" . self::amount($b) . '</b> بدهکار است',
            $b < 0 => "💰 تو به {$n} <b>" . self::amount(-$b) . '</b> بدهکاری',
            default => "✅ حساب {$n} تسویه است",
        };
    }

    /** Linked-friend perspective on the same number. */
    public static function friendBalance(string $ownerName, int $b): string
    {
        $n = '<b>' . Text::e($ownerName) . '</b>';
        return match (true) {
            $b > 0 => "💰 تو به {$n} <b>" . self::amount($b) . '</b> بدهکاری',
            $b < 0 => "💰 {$n} به تو <b>" . self::amount(-$b) . '</b> بدهکار است',
            default => "✅ حساب شما با {$n} تسویه است",
        };
    }

    /** Compact balance: "طلب ۲٬۰۰۰" / "بدهی ۲٬۰۰۰" / "تسویه". */
    public static function short(int $b, bool $friend = false): string
    {
        if ($b === 0) {
            return 'تسویه';
        }
        $credit = $friend ? $b < 0 : $b > 0;
        return ($credit ? 'طلب ' : 'بدهی ') . Money::format($b);
    }

    /** @param array<string,mixed> $r */
    public static function txLine(array $r, bool $withName = false, bool $friend = false): string
    {
        $delta = (int)$r['delta'];
        $line = ($delta > 0 ? '➕' : '➖') . ' <b>' . Money::format($delta) . '</b>';
        if ($withName && isset($r['contact_name'])) {
            $line .= ' · ' . Text::e((string)$r['contact_name']);
        }
        if (!empty($r['reason'])) {
            $line .= ' — ' . Text::e((string)$r['reason']);
        }
        $line .= "\n     <i>" . Jalali::dateTime((int)$r['created_at']) . '</i>';
        if (isset($r['running'])) {
            $line .= ' · ' . self::short((int)$r['running'], $friend);
        }
        if (($r['source'] ?? 'manual') === 'claim') {
            $line .= ' · ✔️تاییدشده';
        }
        return $line . ' · <code>#' . $r['id'] . '</code>';
    }
}

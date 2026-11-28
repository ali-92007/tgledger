<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Amounts are integers in Toman. Parses human input such as:
 *   2000000 · 2,000,000 · ۲ میلیون · 2m · 500 هزار · 500k · ۲ میلیون و ۵۰۰ هزار · 1.5 میلیون
 */
final class Money
{
    private const MULT = [
        'هزار' => 1_000, 'k' => 1_000,
        'میلیون' => 1_000_000, 'م' => 1_000_000, 'm' => 1_000_000, 'mil' => 1_000_000, 'million' => 1_000_000,
        'میلیارد' => 1_000_000_000, 'b' => 1_000_000_000, 'bil' => 1_000_000_000,
        'تومان' => 1, 'تومن' => 1, 'ت' => 1, 't' => 1, 'toman' => 1,
    ];
    private const TOMAN = ['تومان', 'تومن', 'ت', 't', 'toman'];

    public static function format(int $n): string
    {
        return Fa::digits(number_format(abs($n), 0, '.', '٬'));
    }

    /**
     * Parse an amount starting at token $i.
     * @param list<string> $tokens
     * @return array{0:int,1:int}|null [amount, index of next unconsumed token]
     */
    public static function parseAt(array $tokens, int $i): ?array
    {
        $j = $i;
        $total = 0;
        $any = false;
        while ($j < count($tokens)) {
            $part = self::part($tokens, $j);
            if ($part === null) {
                break;
            }
            [$value, $j] = $part;
            $total += $value;
            $any = true;
            if (($tokens[$j] ?? null) === 'و' && self::part($tokens, $j + 1) !== null) {
                $j++;
                continue;
            }
            break;
        }
        if (!$any || $total <= 0) {
            return null;
        }
        if (isset($tokens[$j]) && in_array(Fa::norm($tokens[$j]), self::TOMAN, true)) {
            $j++;
        }
        return [$total, $j];
    }

    public static function parse(string $s): ?int
    {
        $t = Fa::tokens($s);
        $r = self::parseAt($t, 0);
        return ($r !== null && $r[1] === count($t)) ? $r[0] : null;
    }

    /** @return array{0:int,1:int}|null */
    private static function part(array $t, int $j): ?array
    {
        $tok = Fa::norm((string)($t[$j] ?? ''));
        $tok = str_replace(',', '', $tok);
        if ($tok === '' || !preg_match('/^(\d+(?:[.\/]\d+)?|\.\d+)(.*)$/u', $tok, $m)) {
            return null;
        }
        $num = (float)str_replace('/', '.', $m[1]);
        $unit = trim((string)preg_replace('/(تومان|تومن|toman)$/u', '', trim($m[2])));
        $used = 1;
        if ($unit === '') {
            $next = Fa::norm((string)($t[$j + 1] ?? ''));
            if ($next !== '' && isset(self::MULT[$next])) {
                $unit = $next;
                $used = 2;
            }
        }
        if ($unit === '') {
            $mult = 1;
        } elseif (isset(self::MULT[$unit])) {
            $mult = self::MULT[$unit];
        } else {
            return null;
        }
        return [(int)round($num * $mult), $j + $used];
    }
}

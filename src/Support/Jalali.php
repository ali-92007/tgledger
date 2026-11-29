<?php
declare(strict_types=1);

namespace App\Support;

/** Gregorian → Jalali (Solar Hijri) for display. Timezone: Asia/Tehran. */
final class Jalali
{
    /** @return array{0:int,1:int,2:int} */
    public static function fromGregorian(int $gy, int $gm, int $gd): array
    {
        $gdm = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        $gy2 = $gm > 2 ? $gy + 1 : $gy;
        $days = 355666 + (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100)
            + intdiv($gy2 + 399, 400) + $gd + $gdm[$gm - 1];
        $jy = -1595 + 33 * intdiv($days, 12053);
        $days %= 12053;
        $jy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $jy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        if ($days < 186) {
            $jm = 1 + intdiv($days, 31);
            $jd = 1 + ($days % 31);
        } else {
            $jm = 7 + intdiv($days - 186, 30);
            $jd = 1 + (($days - 186) % 30);
        }
        return [$jy, $jm, $jd];
    }

    /** @return array{0:int,1:int,2:int} */
    public static function toGregorian(int $jy, int $jm, int $jd): array
    {
        $jy += 1595;
        $days = -355668 + (365 * $jy) + intdiv($jy, 33) * 8 + intdiv(($jy % 33) + 3, 4) + $jd
            + ($jm < 7 ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);
        $gy = 400 * intdiv($days, 146097);
        $days %= 146097;
        if ($days > 36524) {
            $gy += 100 * intdiv(--$days, 36524);
            $days %= 36524;
            if ($days >= 365) {
                $days++;
            }
        }
        $gy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $gy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        $gd = $days + 1;
        $leap = ($gy % 4 === 0 && $gy % 100 !== 0) || $gy % 400 === 0;
        $sal = [0, 31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        for ($gm = 0; $gm < 13 && $gd > $sal[$gm]; $gm++) {
            $gd -= $sal[$gm];
        }
        return [$gy, $gm, $gd];
    }

    public static function monthLength(int $jy, int $jm): int
    {
        if ($jm <= 6) {
            return 31;
        }
        if ($jm <= 11) {
            return 30;
        }
        // Esfand: 30 days only in a leap year — check by round trip.
        [$gy, $gm, $gd] = self::toGregorian($jy, 12, 30);
        return self::fromGregorian($gy, $gm, $gd) === [$jy, 12, 30] ? 30 : 29;
    }

    /** Jalali Y/M/D → ISO Gregorian "YYYY-MM-DD"; null when the date does not exist. */
    public static function toIso(int $jy, int $jm, int $jd): ?string
    {
        if ($jy < 1300 || $jy > 1700 || $jm < 1 || $jm > 12 || $jd < 1 || $jd > self::monthLength($jy, $jm)) {
            return null;
        }
        return vsprintf('%04d-%02d-%02d', self::toGregorian($jy, $jm, $jd));
    }

    /** ISO "YYYY-MM-DD" → [jy, jm, jd] */
    public static function fromIso(string $iso): array
    {
        [$y, $m, $d] = array_map('intval', explode('-', $iso));
        return self::fromGregorian($y, $m, $d);
    }

    /**
     * Accepts "1405/09/10", "۱۴۰۵-۹-۱۰" (Jalali) or "2026-11-30" (Gregorian, year > 1700) → ISO Gregorian, or null.
     */
    public static function parseDate(string $text): ?string
    {
        $t = strtr(trim($text), ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        if (!preg_match('#^(\d{4})[/\-.](\d{1,2})[/\-.](\d{1,2})$#', $t, $m)) {
            return null;
        }
        [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        if ($y > 1700) {
            return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
        }
        return self::toIso($y, $mo, $d);
    }

    /** Same Jalali day-of-month $n months later (clamped to the month length) → ISO. */
    public static function addMonthsIso(string $iso, int $n): string
    {
        [$jy, $jm, $jd] = self::fromIso($iso);
        $idx = $jy * 12 + ($jm - 1) + $n;
        $ny = intdiv($idx, 12);
        $nm = $idx % 12 + 1;
        return self::toIso($ny, $nm, min($jd, self::monthLength($ny, $nm))) ?? $iso;
    }

    /** "۶ آذر ۱۴۰۵" for an ISO date. */
    public static function longIso(string $iso): string
    {
        [$y, $m, $d] = self::fromIso($iso);
        return Fa::digits($d . ' ' . self::MONTHS[$m - 1] . ' ' . $y);
    }

    /** "1405/09/06" (Persian digits) for an ISO date. */
    public static function shortIso(string $iso): string
    {
        [$y, $m, $d] = self::fromIso($iso);
        return Fa::digits(sprintf('%04d/%02d/%02d', $y, $m, $d));
    }

    /** Today's calendar day in Tehran as ISO. */
    public static function todayIso(?int $ts = null): string
    {
        return (new \DateTimeImmutable('@' . ($ts ?? time())))->setTimezone(new \DateTimeZone('Asia/Tehran'))->format('Y-m-d');
    }

    private const MONTHS = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];

    /** "آذر ۱۴۰۵" for now (or $ts) */
    public static function monthYear(?int $ts = null): string
    {
        $d = (new \DateTimeImmutable('@' . ($ts ?? time())))->setTimezone(new \DateTimeZone('Asia/Tehran'));
        [$y, $m] = self::fromGregorian((int)$d->format('Y'), (int)$d->format('n'), (int)$d->format('j'));
        return Fa::digits(self::MONTHS[$m - 1] . ' ' . $y);
    }

    /** "۶ آذر ۱۴۰۵" */
    public static function long(int $ts): string
    {
        $d = (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone('Asia/Tehran'));
        [$y, $m, $dd] = self::fromGregorian((int)$d->format('Y'), (int)$d->format('n'), (int)$d->format('j'));
        return Fa::digits($dd . ' ' . self::MONTHS[$m - 1] . ' ' . $y);
    }

    public static function time(int $ts): string
    {
        $d = (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone('Asia/Tehran'));
        return Fa::digits($d->format('H:i'));
    }

    public static function date(int $ts): string
    {
        $d = (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone('Asia/Tehran'));
        [$y, $m, $dd] = self::fromGregorian((int)$d->format('Y'), (int)$d->format('n'), (int)$d->format('j'));
        return Fa::digits(sprintf('%04d/%02d/%02d', $y, $m, $dd));
    }

    public static function dateTime(int $ts): string
    {
        $d = (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone('Asia/Tehran'));
        return self::date($ts) . ' ' . Fa::digits($d->format('H:i'));
    }
}

<?php
declare(strict_types=1);

namespace App\Support;

use App\Service\PlanService;

/** Text pieces for plans / installments, shared by the bot, reminders and the API. */
final class PlanView
{
    public static function kind(string $kind): string
    {
        return PlanService::KINDS[$kind] ?? 'قسط';
    }

    /** @param array<string,mixed> $p a row that has kind, title, seq, n_parts */
    public static function partTitle(array $p): string
    {
        $t = self::kind((string)$p['kind']) . ' «' . Text::e((string)$p['title']) . '»';
        return (int)$p['n_parts'] > 1 ? $t . ' — قسط ' . Fa::digits((string)$p['seq']) . ' از ' . Fa::digits((string)$p['n_parts']) : $t;
    }

    /** "۱۴۰۵/۰۹/۱۰ (امروز)" / "(۳ روز دیگر)" / "(۲ روز گذشته)" */
    public static function due(string $iso, ?string $today = null): string
    {
        $today ??= Jalali::todayIso();
        $d = (int)round((strtotime($iso . ' 00:00:00 UTC') - strtotime($today . ' 00:00:00 UTC')) / 86400);
        $rel = match (true) {
            $d === 0 => 'امروز',
            $d === 1 => 'فردا',
            $d > 0 => Fa::digits((string)$d) . ' روز دیگر',
            default => Fa::digits((string)-$d) . ' روز گذشته',
        };
        return Jalali::shortIso($iso) . ' (' . $rel . ')';
    }

    /** Days from $today until $iso (negative = overdue). */
    public static function daysUntil(string $iso, ?string $today = null): int
    {
        $today ??= Jalali::todayIso();
        return (int)round((strtotime($iso . ' 00:00:00 UTC') - strtotime($today . ' 00:00:00 UTC')) / 86400);
    }
}

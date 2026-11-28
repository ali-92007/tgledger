<?php
declare(strict_types=1);

namespace App\Support;

/** Parses "/add علی 2 میلیون بابت ناهار" arguments → name, amount, reason. */
final class QuickEntry
{
    /** @return array{name:string, amount:?int, reason:?string} */
    public static function parse(string $args): array
    {
        $t = Fa::tokens($args);
        for ($i = 1, $n = count($t); $i < $n; $i++) {
            $a = Money::parseAt($t, $i);
            if ($a !== null) {
                $reason = trim(implode(' ', array_slice($t, $a[1])));
                return [
                    'name' => implode(' ', array_slice($t, 0, $i)),
                    'amount' => $a[0],
                    'reason' => $reason === '' ? null : $reason,
                ];
            }
        }
        return ['name' => implode(' ', $t), 'amount' => null, 'reason' => null];
    }
}

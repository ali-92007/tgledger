<?php
declare(strict_types=1);

namespace App\Support;

/** Persian text helpers: digits, normalisation, tokenising. */
final class Fa
{
    private const TO_LATIN = [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '٫' => '.', '٬' => ',', '،' => ',',
    ];
    private const TO_PERSIAN = ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
        '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹'];

    public static function latin(string $s): string
    {
        return strtr($s, self::TO_LATIN);
    }

    public static function digits(string $s): string
    {
        return strtr($s, self::TO_PERSIAN);
    }

    /** Canonical form used for comparing / searching names and parsing amounts. */
    public static function norm(string $s): string
    {
        $s = self::latin($s);
        $s = strtr($s, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه', 'ـ' => '', "\u{200c}" => ' ', "\u{200f}" => '', "\u{200e}" => '']);
        $s = mb_strtolower($s);
        return Text::squash($s);
    }

    /** @return list<string> */
    public static function tokens(string $s): array
    {
        return preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}

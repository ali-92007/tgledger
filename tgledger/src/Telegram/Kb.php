<?php
declare(strict_types=1);

namespace App\Telegram;

/** Inline-keyboard builders. */
final class Kb
{
    /** @return array{text:string, callback_data:string} */
    public static function btn(string $text, string $data): array
    {
        return ['text' => $text, 'callback_data' => $data];
    }

    /** @return array{text:string, url:string} */
    public static function url(string $text, string $url): array
    {
        return ['text' => $text, 'url' => $url];
    }

    /** @param list<list<array<string,string>>> $rows */
    public static function inline(array $rows): array
    {
        return ['inline_keyboard' => array_values(array_filter($rows, static fn($r) => $r !== []))];
    }

    /**
     * @param list<array<string,string>> $buttons
     * @return list<list<array<string,string>>>
     */
    public static function grid(array $buttons, int $perRow = 2): array
    {
        return array_chunk($buttons, $perRow);
    }

    public static function cancel(): array
    {
        return self::inline([[self::btn('✖️ انصراف', 'm:cancel')]]);
    }

    /**
     * In groups every callback_data gets "|<userId>" so only the person who opened the panel can use it.
     */
    public static function tag(array $markup, int $userId): array
    {
        foreach ($markup['inline_keyboard'] ?? [] as $i => $row) {
            foreach ($row as $j => $btn) {
                if (isset($btn['callback_data'])) {
                    $markup['inline_keyboard'][$i][$j]['callback_data'] = $btn['callback_data'] . '|' . $userId;
                }
            }
        }
        return $markup;
    }
}

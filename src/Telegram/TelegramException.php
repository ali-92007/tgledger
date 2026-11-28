<?php
declare(strict_types=1);

namespace App\Telegram;

final class TelegramException extends \RuntimeException
{
    public function __construct(string $message, int $code = 0, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message, $code);
    }
}

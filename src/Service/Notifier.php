<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\Logger;
use App\Repo\UserRepo;
use App\Telegram\Api;
use App\Telegram\TelegramException;
use App\Support\Text;

/** Sends a private message to a user (e.g. "your friend recorded a payment"). */
final class Notifier
{
    public function __construct(private Api $api, private UserRepo $users)
    {
    }

    /** @return bool false when the user never started the bot / blocked it */
    public function send(int $userId, string $text, ?array $kb = null): bool
    {
        try {
            $p = ['chat_id' => $userId, 'text' => Text::clip($text, 4000), 'parse_mode' => 'HTML',
                'link_preview_options' => ['is_disabled' => true]];
            if ($kb !== null) {
                $p['reply_markup'] = $kb;
            }
            $this->api->call('sendMessage', $p);
            return true;
        } catch (TelegramException $e) {
            if ($e->getCode() === 403 || $e->getCode() === 400) {
                $this->users->setStarted($userId, false);
            } else {
                Logger::error($e);
            }
            return false;
        }
    }

    public function sendDocument(int $userId, string $path, string $filename, string $caption): bool
    {
        try {
            $this->api->call('sendDocument', [
                'chat_id' => $userId,
                'document' => new \CURLFile($path, 'application/pdf', $filename),
                'caption' => Text::clip($caption, 1024),
                'parse_mode' => 'HTML',
            ]);
            return true;
        } catch (TelegramException $e) {
            if ($e->getCode() === 403 || $e->getCode() === 400) {
                $this->users->setStarted($userId, false);
            } else {
                Logger::error($e);
            }
            return false;
        }
    }
}

<?php
declare(strict_types=1);

namespace App\Telegram;

use App\Core\Container;
use App\Repo\StateRepo;
use App\Support\Text;

/** Per-update context: who, where, what — plus reply helpers. */
final class Ctx
{
    public string $kind = '';
    /** @var array<string,mixed> */
    public array $raw = [];
    /** @var array<string,mixed> */
    public array $from = [];
    /** @var array<string,mixed> */
    public array $chat = [];
    public int $userId = 0;
    public int $chatId = 0;
    public int $threadId = 0;
    public bool $isGroup = false;
    public bool $isPrivate = false;
    public ?string $text = null;
    /** @var array<string,mixed>|null */
    public ?array $contact = null;
    public ?string $cmd = null;
    public string $args = '';
    public bool $foreignCommand = false;
    public ?string $data = null;
    public ?string $callbackId = null;
    public ?int $messageId = null;
    /** @var array<string,mixed> */
    public array $user = [];
    private bool $answered = false;

    public function __construct(public Api $api, public Container $di)
    {
    }

    /** @param array<string,mixed> $u */
    public static function fromUpdate(array $u, Api $api, Container $di, string $botUsername): ?self
    {
        $c = new self($api, $di);
        $msg = null;
        if (isset($u['message'])) {
            $c->kind = 'message';
            $msg = $u['message'];
            $c->from = $msg['from'] ?? [];
            $c->text = isset($msg['text']) ? (string)$msg['text'] : null;
            $c->contact = isset($msg['contact']) && is_array($msg['contact']) ? $msg['contact'] : null;
            $c->messageId = (int)($msg['message_id'] ?? 0);
        } elseif (isset($u['callback_query'])) {
            $cb = $u['callback_query'];
            if (!isset($cb['message'])) {
                return null;
            }
            $c->kind = 'callback';
            $msg = $cb['message'];
            $c->from = $cb['from'] ?? [];
            $c->data = (string)($cb['data'] ?? '');
            $c->callbackId = (string)$cb['id'];
            $c->messageId = (int)($msg['message_id'] ?? 0);
        } elseif (isset($u['my_chat_member'])) {
            $c->kind = 'my_chat_member';
            $msg = $u['my_chat_member'];
            $c->from = $msg['from'] ?? [];
        } else {
            return null;
        }

        $c->raw = $u;
        $c->chat = $msg['chat'] ?? [];
        if (!isset($c->from['id'], $c->chat['id']) || !empty($c->from['is_bot'])) {
            return null;
        }
        $c->userId = (int)$c->from['id'];
        $c->chatId = (int)$c->chat['id'];
        $type = (string)($c->chat['type'] ?? '');
        $c->isGroup = in_array($type, ['group', 'supergroup'], true);
        $c->isPrivate = $type === 'private';
        if (!$c->isGroup && !$c->isPrivate) {
            return null; // channels etc.
        }
        // message_thread_id is only a *topic* when is_topic_message is set (otherwise it is a reply chain).
        if ($c->kind !== 'my_chat_member' && !empty($msg['is_topic_message'])) {
            $c->threadId = (int)($msg['message_thread_id'] ?? 0);
        }

        if ($c->kind === 'message' && $c->text !== null
            && preg_match('#^/([A-Za-z0-9_]+)(?:@([A-Za-z0-9_]+))?(?:\s+(.*))?$#su', $c->text, $m)) {
            $c->cmd = strtolower($m[1]);
            $c->args = trim($m[3] ?? '');
            if (!empty($m[2]) && $botUsername !== '' && strcasecmp($m[2], $botUsername) !== 0) {
                $c->foreignCommand = true;
            }
        }
        return $c;
    }

    // ---- sending -----------------------------------------------------------------------------

    /** @param array<string,mixed> $extra */
    public function reply(string $text, ?array $kb = null, array $extra = []): array
    {
        $p = [
            'chat_id' => $this->chatId,
            'text' => Text::clip($text, 4000),
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ];
        if ($this->threadId > 0) {
            $p['message_thread_id'] = $this->threadId;
        }
        if ($kb !== null) {
            $p['reply_markup'] = $this->isGroup ? Kb::tag($kb, $this->userId) : $kb;
        }
        return (array)$this->api->call('sendMessage', array_merge($p, $extra));
    }

    /** Ask for free-text input. In groups it forces a reply to the asker so privacy mode still delivers it. */
    public function ask(string $text, ?array $kb = null): array
    {
        if (!$this->isGroup) {
            return $this->reply($text, $kb ?? Kb::cancel());
        }
        $name = Text::e((string)($this->from['first_name'] ?? 'دوست من'));
        $mention = '<a href="tg://user?id=' . $this->userId . '">' . $name . '</a>';
        return $this->reply(
            $mention . "\n" . $text . "\n<i>(روی همین پیام ریپلای کن — انصراف: /cancel)</i>",
            null,
            ['reply_markup' => ['force_reply' => true, 'selective' => true]]
        );
    }

    /** Edit the message the button was on (or send a new one when not a callback). */
    public function edit(string $text, ?array $kb = null): void
    {
        if ($this->kind !== 'callback' || !$this->messageId) {
            $this->reply($text, $kb);
            return;
        }
        $p = [
            'chat_id' => $this->chatId,
            'message_id' => $this->messageId,
            'text' => Text::clip($text, 4000),
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ];
        if ($kb !== null) {
            $p['reply_markup'] = $this->isGroup ? Kb::tag($kb, $this->userId) : $kb;
        }
        try {
            $this->api->call('editMessageText', $p);
        } catch (TelegramException $e) {
            if (str_contains($e->getMessage(), 'not modified')) {
                return;
            }
            if (str_contains($e->getMessage(), "can't be edited") || str_contains($e->getMessage(), 'not found')) {
                $this->reply($text, $kb);
                return;
            }
            throw $e;
        }
    }

    public function answer(?string $text = null, bool $alert = false): void
    {
        if ($this->kind !== 'callback' || $this->answered) {
            return;
        }
        $this->answered = true;
        try {
            $this->api->call('answerCallbackQuery', [
                'callback_query_id' => $this->callbackId,
                'text' => $text !== null ? Text::clip($text, 190) : null,
                'show_alert' => $alert,
            ]);
        } catch (TelegramException) {
            // expired query – harmless
        }
    }

    public function sendDocument(string $path, string $filename, string $caption = ''): void
    {
        $p = [
            'chat_id' => $this->chatId,
            'document' => new \CURLFile($path, '', $filename),
            'caption' => $caption,
            'parse_mode' => 'HTML',
        ];
        if ($this->threadId > 0) {
            $p['message_thread_id'] = $this->threadId;
        }
        $this->api->call('sendDocument', $p);
    }

    // ---- conversation state ------------------------------------------------------------------

    /** @return array{name:string,data:array<string,mixed>}|null */
    public function state(): ?array
    {
        return $this->di->get(StateRepo::class)->get($this->userId, $this->chatId);
    }

    /** @param array<string,mixed> $data */
    public function setState(string $name, array $data = []): void
    {
        $this->di->get(StateRepo::class)->set($this->userId, $this->chatId, $name, $data);
    }

    public function clearState(): void
    {
        $this->di->get(StateRepo::class)->clear($this->userId, $this->chatId);
    }

    public function displayName(): string
    {
        $n = trim(($this->from['first_name'] ?? '') . ' ' . ($this->from['last_name'] ?? ''));
        return $n !== '' ? $n : (isset($this->from['username']) ? '@' . $this->from['username'] : (string)$this->userId);
    }
}

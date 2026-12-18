<?php
declare(strict_types=1);

namespace App\Core;

use App\Telegram\Ctx;

/**
 * Routes an update to a handler:
 *   commands   "/add"                        fn(Ctx)
 *   payloads   "/start i_TOKEN"              fn(Ctx, string $payload)
 *   callbacks  "p:v:12" (key "p:v", args)    fn(Ctx, list<string> $args)
 *   states     free text while in a flow     fn(Ctx, array $stateData)
 */
final class Router
{
    /** @var array<string, callable> */
    private array $commands = [];
    /** @var array<string, callable> */
    private array $callbacks = [];
    /** @var array<string, callable> */
    private array $states = [];
    /** @var array<string, callable> */
    private array $payloads = [];
    private $myChatMember = null;
    private $fallback = null;

    /** @param string|list<string> $names */
    public function command(string|array $names, callable $handler): void
    {
        foreach ((array)$names as $n) {
            $this->commands[strtolower($n)] = $handler;
        }
    }

    public function startPayload(string $prefix, callable $handler): void
    {
        $this->payloads[$prefix] = $handler;
    }

    public function callback(string $key, callable $handler): void
    {
        $this->callbacks[$key] = $handler;
    }

    public function state(string $name, callable $handler): void
    {
        $this->states[$name] = $handler;
    }

    public function onMyChatMember(callable $handler): void
    {
        $this->myChatMember = $handler;
    }

    public function fallback(callable $handler): void
    {
        $this->fallback = $handler;
    }

    public function hasCommand(string $name): bool
    {
        return isset($this->commands[$name]);
    }

    public function dispatch(Ctx $c): void
    {
        switch ($c->kind) {
            case 'my_chat_member':
                if ($this->myChatMember) {
                    ($this->myChatMember)($c);
                }
                return;

            case 'callback':
                $this->dispatchCallback($c);
                return;

            case 'message':
                $this->dispatchMessage($c);
                return;
        }
    }

    private function dispatchCallback(Ctx $c): void
    {
        $data = (string)$c->data;
        if (($pos = strrpos($data, '|')) !== false) {
            $tag = substr($data, $pos + 1);
            $data = substr($data, 0, $pos);
            if ((string)$c->userId !== $tag) {
                $c->answer('این پنل برای شخص دیگری باز شده. خودت دستور را بزن 🙂', true);
                return;
            }
        } elseif ($c->isGroup) {
            $c->answer('این دکمه قدیمی است؛ دوباره دستور را بزن.', true);
            return;
        }

        $parts = explode(':', $data);
        $two = $parts[0] . ':' . ($parts[1] ?? '');
        if (isset($this->callbacks[$two])) {
            ($this->callbacks[$two])($c, array_slice($parts, 2));
        } elseif (isset($this->callbacks[$parts[0]])) {
            ($this->callbacks[$parts[0]])($c, array_slice($parts, 1));
        } else {
            $c->answer();
        }
    }

    private function dispatchMessage(Ctx $c): void
    {
        if ($c->foreignCommand) {
            return;
        }
        if ($c->cmd !== null) {
            $c->clearState(); // a new command always aborts a running flow
            if ($c->cmd === 'start' && $c->args !== '') {
                foreach ($this->payloads as $prefix => $handler) {
                    if (str_starts_with($c->args, $prefix)) {
                        $handler($c, substr($c->args, strlen($prefix)));
                        return;
                    }
                }
            }
            if (isset($this->commands[$c->cmd])) {
                ($this->commands[$c->cmd])($c);
            } elseif ($c->isPrivate && $this->fallback) {
                ($this->fallback)($c);
            }
            return;
        }

        if ($c->text !== null || $c->contact !== null) {
            $st = $c->state();
            if ($st !== null && isset($this->states[$st['name']])) {
                ($this->states[$st['name']])($c, $st['data']);
                return;
            }
            if ($c->isPrivate && $this->fallback) {
                ($this->fallback)($c);
            }
        }
    }
}

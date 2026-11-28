<?php
declare(strict_types=1);

namespace App\Modules\Core;

use App\Core\Router;
use App\Support\Text;
use App\Telegram\Ctx;
use App\Telegram\Kb;

/**
 * Group onboarding. Every member activates the bot for *their own* ledger with /setgroup inside
 * the topic they want; commands from people who did not activate are ignored there.
 */
final class GroupHandler extends BaseHandler
{
    public function register(Router $r): void
    {
        $r->command('setgroup', [$this, 'setGroup']);
        $r->command('ungroup', [$this, 'ungroup']);
        $r->command('groups', fn(Ctx $c) => $this->listView($c));
        $r->callback('g:list', fn(Ctx $c) => $this->listView($c));
        $r->callback('g:unb', [$this, 'unbind']);
        $r->onMyChatMember([$this, 'onMyChatMember']);
    }

    public function setGroup(Ctx $c): void
    {
        if (!$c->isGroup) {
            $c->reply(
                "🏠 این دستور باید داخل گروه (یا تاپیک مالی) زده شود.\n۱) ربات را به گروه اضافه کن\n۲) داخل تاپیک دلخواه <code>/setgroup</code> بزن",
                Kb::inline([[Kb::url('➕ افزودن ربات به گروه', $this->bot()->groupLink())]])
            );
            return;
        }
        $title = (string)($c->chat['title'] ?? 'گروه');
        $this->bindings()->bind($c->userId, $c->chatId, $c->threadId, $title);
        $this->users()->setOnboarded($c->userId);

        $started = (bool)$this->users()->find($c->userId)['started'];
        $c->reply(
            '✅ این ' . ($c->threadId > 0 ? 'تاپیک' : 'گروه') . ' برای حساب‌کتاب <b>' . Text::e($c->displayName()) . "</b> فعال شد.\n"
            . "هر عضوی که خودش هم /setgroup بزند، دفتر جداگانه‌ی خودش را دارد؛ دفترها کاملاً از هم جدا هستند.\n\n"
            . $this->menu()->homeText($c->userId, $c->displayName()),
            $this->withStartButton($this->menu()->homeKeyboard($c->userId, false), $started)
        );
        if ($started) {
            $this->notifier()->send($c->userId, '🏠 گروه «' . Text::e($title) . '» به دفتر تو وصل شد. می‌توانی همان‌جا /start بزنی یا همین‌جا هم ادامه بدهی.');
        }
    }

    /** Group members who never opened a private chat can't receive DMs; give them a button for it. */
    private function withStartButton(array $kb, bool $started): array
    {
        if (!$started) {
            $kb['inline_keyboard'][] = [Kb::url('🔔 استارت در پیوی (برای اعلان‌ها)', $this->bot()->link('g'))];
        }
        return $kb;
    }

    public function ungroup(Ctx $c): void
    {
        if (!$c->isGroup) {
            $this->listView($c);
            return;
        }
        $ok = $this->bindings()->unbindThread($c->userId, $c->chatId, $c->threadId);
        $c->reply($ok ? '🔕 ربات برای حساب تو در این تاپیک غیرفعال شد.' : 'اینجا فعال نبود.');
    }

    public function listView(Ctx $c): void
    {
        $list = $this->bindings()->forUser($c->userId);
        if ($list === []) {
            $c->edit(
                "هنوز گروهی معرفی نکردی.\nربات را به گروهت اضافه کن و داخل تاپیک مالی <code>/setgroup</code> بزن.",
                Kb::inline([[Kb::url('➕ افزودن ربات به گروه', $this->bot()->groupLink())], [Kb::btn('🏠 منو', 'm:home')]])
            );
            return;
        }
        $rows = [];
        foreach ($list as $b) {
            $rows[] = [Kb::btn('🗑 ' . Text::clip((string)$b['title'], 24) . ($b['thread_id'] ? ' (تاپیک)' : ''), 'g:unb:' . $b['id'])];
        }
        $rows[] = [Kb::url('➕ گروه دیگر', $this->bot()->groupLink()), Kb::btn('🏠 منو', 'm:home')];
        $c->edit('🏠 <b>گروه‌های فعال تو</b> (برای غیرفعال‌سازی روی هرکدام بزن):', Kb::inline($rows));
    }

    public function unbind(Ctx $c, array $a): void
    {
        $this->bindings()->unbind($c->userId, (int)($a[0] ?? 0));
        $c->answer('غیرفعال شد');
        $this->listView($c);
    }

    public function onMyChatMember(Ctx $c): void
    {
        $m = $c->raw['my_chat_member'];
        $old = (string)($m['old_chat_member']['status'] ?? '');
        $new = (string)($m['new_chat_member']['status'] ?? '');

        if ($c->isGroup) {
            if (in_array($new, ['member', 'administrator'], true) && in_array($old, ['left', 'kicked', ''], true)) {
                $c->reply(
                    "سلام! 👋 من دفتر حساب‌کتابم.\nهرکس که می‌خواهد از من استفاده کند، داخل تاپیکِ دلخواه (مثلاً «مالی») بنویسد:\n<code>/setgroup</code>\n\nهر نفر دفتر جداگانه‌ی خودش را دارد."
                );
            } elseif (in_array($new, ['left', 'kicked'], true)) {
                $this->bindings()->removeChat($c->chatId);
            }
            return;
        }
        if ($new === 'kicked') {
            $this->users()->setStarted($c->userId, false);
        } elseif ($new === 'member') {
            $this->users()->setStarted($c->userId, true);
        }
    }
}

<?php
declare(strict_types=1);

namespace App\Modules\Core;

use App\Core\Router;
use App\Support\Text;
use App\Telegram\Ctx;

/** Optional personal details used on invitations and as invoice issuer defaults. */
final class PersonalProfileHandler extends BaseHandler
{
    public function register(Router $r): void
    {
        $r->command('profile', [$this, 'start']);
        $r->callback('m:profile', fn(Ctx $c) => $this->start($c));
        $r->state('personal_profile_name', [$this, 'saveName']);
        $r->state('personal_profile_phone', [$this, 'savePhone']);
        $r->state('personal_profile_address', [$this, 'saveAddress']);
    }

    public function start(Ctx $c): void
    {
        if (!$c->isPrivate) {
            $c->reply('برای ثبت مشخصات شخصی، در پیوی ربات دستور /profile را بزن.');
            return;
        }
        $profile = $this->users()->find($c->userId);
        $c->setState('personal_profile_name');
        $c->reply(
            "👤 <b>مشخصات شخصی</b>\n"
            . "این اطلاعات اختیاری است. نام کامل در معرفی دعوت‌ها می‌آید و پیش‌فرض صادرکنندهٔ فاکتور است؛ تلفن و نشانی هم پیش‌فرض فاکتورها هستند. مشخصات جداگانهٔ صادرکننده اولویت دارند.\n\n"
            . 'نام و نام خانوادگی را بفرست'
            . (!empty($profile['profile_name']) ? ' (فعلی: ' . Text::e((string)$profile['profile_name']) . ')' : '')
            . ':'
        );
    }

    public function saveName(Ctx $c): void
    {
        $name = trim((string)$c->text);
        if ($name === '') {
            $c->reply('لطفاً نام و نام خانوادگی را بفرست.');
            return;
        }
        $this->users()->setProfileName($c->userId, $name);
        $this->askPhone($c);
    }

    public function savePhone(Ctx $c): void
    {
        if ($c->contact !== null) {
            $contactUserId = (int)($c->contact['user_id'] ?? 0);
            if ($contactUserId !== $c->userId) {
                $c->reply('فقط شمارهٔ خودت را با دکمهٔ تلگرام بفرست یا شماره را دستی وارد کن.');
                return;
            }
            $phone = trim((string)($c->contact['phone_number'] ?? ''));
        } else {
            $phone = trim((string)$c->text);
        }

        if ($this->isSkip($phone)) {
            $this->askAddress($c);
            return;
        }
        if ($this->isClear($phone)) {
            $this->users()->setProfilePhone($c->userId, '');
            $this->askAddress($c);
            return;
        }
        if ($phone === '') {
            $c->reply('شماره را دستی وارد کن، از دکمهٔ اشتراک‌گذاری استفاده کن یا «رد کردن» را بزن.');
            return;
        }
        $this->users()->setProfilePhone($c->userId, $phone);
        $this->askAddress($c);
    }

    public function saveAddress(Ctx $c): void
    {
        $address = trim((string)$c->text);
        if ($this->isSkip($address)) {
            $this->finish($c);
            return;
        }
        if ($this->isClear($address)) {
            $this->users()->setProfileAddress($c->userId, '');
            $this->finish($c);
            return;
        }
        if ($address === '') {
            $c->reply('نشانی را بفرست یا «رد کردن» را بزن.');
            return;
        }
        $this->users()->setProfileAddress($c->userId, $address);
        $this->finish($c);
    }

    private function askPhone(Ctx $c): void
    {
        $c->setState('personal_profile_phone');
        $c->reply(
            'شماره تلفنت را بفرست یا با دکمهٔ تلگرام شمارهٔ خودت را به اشتراک بگذار. این شماره فقط در فاکتورها نمایش داده می‌شود؛ «رد کردن» شمارهٔ فعلی را نگه می‌دارد.',
            [
                'keyboard' => [
                    [['text' => '📱 اشتراک شمارهٔ خودم', 'request_contact' => true]],
                    [['text' => 'رد کردن'], ['text' => 'پاک کردن']],
                ],
                'resize_keyboard' => true,
                'one_time_keyboard' => true,
            ]
        );
    }

    private function askAddress(Ctx $c): void
    {
        $c->setState('personal_profile_address');
        $c->reply(
            'نشانی را برای درج در فاکتورها بفرست؛ «رد کردن» نشانی فعلی را نگه می‌دارد و «پاک کردن» آن را حذف می‌کند.',
            [
                'keyboard' => [[['text' => 'رد کردن'], ['text' => 'پاک کردن']]],
                'resize_keyboard' => true,
                'one_time_keyboard' => true,
            ]
        );
    }

    private function finish(Ctx $c): void
    {
        $c->clearState();
        $c->reply(
            '✅ مشخصاتت ذخیره شد. هر زمان خواستی با /profile می‌توانی آن‌ها را تغییر بدهی.',
            null,
            ['reply_markup' => ['remove_keyboard' => true]]
        );
    }

    private function isSkip(string $value): bool
    {
        return in_array(Text::squash($value), ['رد کردن', 'رد', 'skip'], true);
    }

    private function isClear(string $value): bool
    {
        return Text::squash($value) === 'پاک کردن';
    }
}

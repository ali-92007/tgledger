# TgLedger — ربات حساب‌کتاب شخصی (PHP + SQLite / MariaDB + مینی‌اپ Vue)

دفتر بدهی/طلب شخصی با افراد، داخل پیوی یا تاپیک گروه خصوصی خودت. هر کاربر دفتر کاملاً جدا دارد.

## نیازمندی‌ها
PHP ≥ 8.1 با `pdo_sqlite`، `curl`، `mbstring`. برای خروجی `.xlsx` واقعی افزونه‌ی `xlswriter` (اگر نباشد خودکار CSV می‌دهد که اکسل باز می‌کند).

## راه‌اندازی
```bash
cp .env.example .env        # BOT_TOKEN و WEBHOOK_SECRET و WEBHOOK_URL را پر کن
php bin/migrate.php         # (خودکار هم اجرا می‌شود)
php bin/setwebhook.php      # وبهوک + منوی دستورها
```
هاست باید فقط پوشه‌ی `public/` را سرو کند (یا حداقل `.env` و `storage/` از بیرون قابل دانلود نباشند).
بدون HTTPS/لوکال: `php bin/poll.php`.

نصب xlswriter: `pecl install xlswriter` و `extension=xlswriter` در php.ini.

## استفاده
1. `/start` → ربات می‌گوید گروهت را معرفی کن؛ با دکمه به گروه اضافه‌اش کن و داخل تاپیک «مالی» بنویس `/setgroup`.
   هر عضو گروه که خودش `/setgroup` بزند دفتر جداگانه‌ی خودش را دارد؛ بقیه در آن تاپیک نادیده گرفته می‌شوند.
2. افراد: `/person add علی` · `/person` · `/person علی` · `/person rename علی | علی رضا` · `/person del علی`
3. ثبت: `/add علی ۲ میلیون بابت ناهار` (به طلب اضافه) · `/sub علی 500 هزار بابت قبض` (کم می‌شود).
   فقط `/add` یا `/sub` بزنی با دکمه‌ها ادامه می‌دهد. بعد از هر ثبت جمع نهایی نشان داده می‌شود و دکمه‌ی «لغو» دارد.
   مبلغ‌ها: `2m` `500k` `۲ میلیون و ۵۰۰ هزار` `2,500,000` `1.5 میلیون`
4. گزارش: `/statement علی` (با مانده‌ی جاری هر ردیف، تاریخ شمسی) · `/summary` · `/export [نام]` · `/undo`
5. دوست: در کارت شخص «🔗 لینک دعوت» → دوستت قبول می‌کند → حساب خودش با تو را می‌بیند (فقط همان یک حساب) و با `/paid 1m بابت …` اعلام پرداخت می‌کند.
   تا تو تایید نکنی چیزی در دفترت ثبت نمی‌شود. او می‌تواند خودش هم دفتر شخصی بسازد.

نکته‌ی گروه: برای ادامه‌ی مرحله‌ها در گروه روی پیام ربات ریپلای کن (با «Privacy mode» روشن هم کار می‌کند). دکمه‌های پنل فقط برای کسی که پنل را باز کرده فعال است.

## ساختار (OOP، ماژولار)
```
public/index.php      وبهوک ربات      public/api.php   API مینی‌اپ      public/app/   بیلد مینی‌اپ
bin/                  setwebhook · poll · migrate · remind (کرون یادآوری) · migrate-to-mariadb
miniapp/              پروژه‌ی Vite + Vue 3 (RTL، تم تلگرام)
src/App.php           هسته: wiring، مایگریشن، dedupe آپدیت‌ها، گیت گروه
src/Core/             Container · Router · Database(SQLite|MariaDB) · Migrator · EventBus · ModuleInterface
src/Api/              Kernel · ApiRouter · InitData (اعتبارسنجی HMAC تلگرام) · ApiProviderInterface
src/Telegram/         Api · Ctx (reply/edit/ask/state) · Kb
src/Repo/             دسترسی به داده (همه با user_id اسکوپ می‌شوند)
src/Service/          Ledger · Claim · Link · Export · Settlement · Plan · Reminder · Notifier · AccessPolicy
src/Modules/Core/     دفتر: افراد، افزودن/کسر، صورت‌حساب، اکسل، دوست، تسویه + CoreApi + Schema
src/Modules/Installments/  اقساط (وام/چک/قرض): هندلر ربات + API
tests/                smoke.php (ربات) · api.php (مینی‌اپ + تسویه + اقساط) — روی SQLite و MariaDB
```
قرارداد علامت: `balance > 0` یعنی طرف به من بدهکار است. تراکنش‌ها هرگز حذف نمی‌شوند؛ لغو = `voided_at`.

## مینی‌اپ
- ساخت: `cd miniapp && npm i && npm run build` (خروجی در `public/app/`، داخل ریپو commit شده تا روی هاست بدون Node هم کار کند).
- `.env`: `WEBAPP_URL=https://دامنه‌ی-تو/…/public/app/` (HTTPS اجباری است). `php bin/setwebhook.php` دکمه‌ی منوی ربات را هم می‌گذارد؛ دکمه‌ی «📱 مینی‌اپ» در منوی پیوی و `/app` هم هست.
- ورود: تلگرام داده‌ی امضاشده (initData) می‌فرستد و سرور با HMAC توکن ربات چک می‌کند؛ session/پسورد لازم نیست و هر کاربر فقط دفتر خودش را می‌بیند. اگر `telegram.org` فیلتر باشد هم کار می‌کند (داده از hash آدرس خوانده می‌شود).
- توسعه‌ی لوکال: `php -S localhost:8080 -t public` و در `miniapp/` دستور `npm run dev`. برای مرورگر بدون تلگرام: `API_DEV_TOKEN` در `.env` و `VITE_DEV_AUTH=<token>:<telegramId>` (روی production خالی بماند).

## تسویه
وقتی مانده‌ی یک شخص **صفر** است، «✅ تسویه» (در مینی‌اپ، دکمه‌ی کارت شخص، یا `/settle نام`) دوره‌ی جاری را با یک عنوان (مثلاً «تسویه آذر ۱۴۰۵») می‌بندد. ردیف‌ها حذف نمی‌شوند؛ صورت‌حساب و اکسل پیش‌فرض فقط ردیف‌های جدید را نشان می‌دهند. لیست تسویه‌های قبلی با عنوان در مینی‌اپ (نوار دوره‌ها) و ربات («📚 تسویه‌های قبلی») هست و هر دوره یا «همه» جداگانه اکسل می‌شود.

## اقساط (وام / چک / قرض)
- تعریف در مینی‌اپ (تب «اقساط»): نوع، جهت (طلب من / بدهی من)، شخص (اختیاری)، مبلغ هر قسط یا مبلغ کل، تعداد، اولین سررسید شمسی (هر ماه همان روز، در ماه‌های کوتاه‌تر روز آخر)، چک با شماره و سررسید.
- هر کاربر می‌تواند وام/چک خودش را بدون هیچ شخصی هم ثبت کند. اگر شخص انتخاب شود، اختیاری در حسابش ثبت می‌شود و با هر قسط مانده به‌روز می‌شود.
- اگر شخص با لینک دعوت متصل باشد: اقساط را در مینی‌اپ/ربات می‌بیند، یادآوری می‌گیرد و با «✅ پرداخت کردم» اعلام می‌کند؛ بعد از **تایید صاحب حساب** ثبت می‌شود.
- یادآوری: `bin/remind.php` را در کرون بگذار (`0 * * * * php /مسیر/bin/remind.php`). هر قسط از N روز قبل (انتخابی) تا پرداخت، روزی یک‌بار (حداکثر ۱۰ بار) برای صاحب و طرف متصل پیام با دکمه‌های شیشه‌ای می‌فرستد. ساعت شروع: `REMIND_HOUR` (پیش‌فرض ۹ به وقت تهران).

## MariaDB
1. در `.env`: `DB_HOST DB_PORT DB_NAME DB_USER DB_PASS` (دیتابیس باید از قبل ساخته شده باشد، `utf8mb4`).
2. `php bin/migrate-to-mariadb.php --dry-run` سپس `php bin/migrate-to-mariadb.php` — اسکیما را می‌سازد، همه‌ی داده‌ها را با همان id ها کپی می‌کند و تعداد ردیف‌ها و جمع مبالغ را مقایسه می‌کند (فایل SQLite دست‌نخورده می‌ماند).
3. `DB_DRIVER=mariadb` را در `.env` بگذار. از این به بعد ربات و مینی‌اپ روی MariaDB کار می‌کنند.

## توسعه
- **ماژول جدید** (فاکتور، پیش‌فاکتور، پلن فروش…): کلاسی بنویس که `ModuleInterface` را پیاده کند (مایگریشن‌ها + ثبت هندلرها/لیسنرها) و در `App::modules()` اضافه‌اش کن. تراکنش‌ها ستون‌های `ref_type/ref_id` دارند تا فاکتور به دفتر وصل شود؛ پول فقط از `LedgerService::record()` عبور می‌کند.
- **رویدادها**: `tx.recorded`، `tx.voided`، `claim.*`، `settlement.created`، `plan.created`، `installment.paid/claimed/rejected` (بعد از commit ارسال می‌شوند).
- **پلن فروش**: ستون‌های `users.plan/plan_expires_at` آماده‌اند؛ شرط دسترسی را در `AccessPolicy` بگذار.
- **مینی‌اپ**: ماژول‌ها `ApiProviderInterface` را پیاده می‌کنند و روت‌های JSON خودشان را روی `public/api.php` ثبت می‌کنند (نمونه: `CoreApi`، `InstallmentsApi`).
- **دیتابیس**: SQL به لهجه‌ی SQLite نوشته می‌شود؛ `Database::translate()` موارد اختلاف (`INSERT OR IGNORE`، `ON CONFLICT`) را برای MariaDB تبدیل می‌کند و مایگریشن‌ها می‌توانند `['sqlite'=>…, 'mysql'=>…]` باشند.
- محدودیت: `ALLOWED_USERS` در `.env` استفاده را به آیدی‌های مشخص محدود می‌کند (دوستِ دعوت‌شده همیشه مجاز است).

## تست
```
php tests/smoke.php          # ربات (جریان‌ها با Telegram جعلی)
php tests/api.php            # API مینی‌اپ: auth، ایزوله‌بودن، تسویه، اقساط، یادآوری
TEST_DB=mysql TEST_DB_NAME=tgl_test TEST_DB_USER=tg TEST_DB_PASS=… php tests/api.php   # همان تست‌ها روی MariaDB (همه‌ی جدول‌های آن دیتابیس پاک می‌شود!)
```

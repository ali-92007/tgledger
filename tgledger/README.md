# TgLedger — ربات حساب‌کتاب شخصی (PHP + SQLite)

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
public/index.php      وبهوک         bin/  setwebhook · poll · migrate
src/App.php           هسته: wiring، مایگریشن، dedupe آپدیت‌ها، گیت گروه
src/Core/             Container · Router · Database(SQLite) · Migrator · EventBus · ModuleInterface
src/Telegram/         Api · Ctx (reply/edit/ask/state) · Kb
src/Repo/             دسترسی به داده (همه با user_id اسکوپ می‌شوند)
src/Service/          LedgerService · ClaimService · LinkService · ExportService · Notifier · AccessPolicy
src/Export/           ExporterInterface → XlsxExporter (xlswriter) · CsvExporter
src/Modules/Core/     دستورها و دکمه‌ها (Home/Person/Entry/Statement/Share/Group) + Schema
tests/smoke.php       تست سرتاسری با Telegram جعلی
```
قرارداد علامت: `balance > 0` یعنی طرف به من بدهکار است. تراکنش‌ها هرگز حذف نمی‌شوند؛ لغو = `voided_at`.

## توسعه
- **ماژول جدید** (فاکتور، پیش‌فاکتور، پلن فروش…): کلاسی بنویس که `ModuleInterface` را پیاده کند (مایگریشن‌ها + ثبت هندلرها/لیسنرها) و در `App::modules()` اضافه‌اش کن. تراکنش‌ها ستون‌های `ref_type/ref_id` دارند تا فاکتور به دفتر وصل شود؛ پول فقط از `LedgerService::record()` عبور می‌کند.
- **رویدادها**: `tx.recorded`، `tx.voided`، `claim.created/approved/rejected` (بعد از commit ارسال می‌شوند).
- **پلن فروش**: ستون‌های `users.plan/plan_expires_at` آماده‌اند؛ شرط دسترسی را در `AccessPolicy` بگذار.
- **مینی‌اپ**: سرویس‌ها از تلگرام جدا هستند؛ یک `public/api.php` بساز که initData وب‌اپ را اعتبارسنجی کند (HMAC با توکن) و همان `LedgerService`/`ContactRepo` را صدا بزند.
- محدودیت: `ALLOWED_USERS` در `.env` استفاده را به آیدی‌های مشخص محدود می‌کند (دوستِ دعوت‌شده همیشه مجاز است).

## تست
`php tests/smoke.php` (حدود ۶۵ بررسی: پارس مبلغ، گروه/تاپیک، ثبت، لغو، اکسل، لینک دوست، تایید/رد، ایزوله‌بودن دفترها).

# TgLedger
<img src="https://github.com/ali-92007/tgledger/blob/docs/readme-improvement/banner.png?raw=true" alt="banner" />
<div dir="rtl" lang="fa">

یک دفتر حساب شخصی برای بدهی‌ها و طلب‌ها با افراد، در چت خصوصی یا تاپیک‌های گروه خصوصی تلگرام. هر حساب‌کاربر کاملاً جدا و مستقل است.

## نیازمندی‌ها

PHP ≥ 8.1 با افزونه‌های `pdo_sqlite`، `curl`، `mbstring` و `gd` و Composer. برای نصب وابستگی تولید فاکتور PDF اجرا کنید: `composer install`. برای خروجی واقعی `.xlsx` افزونه‌ی `xlswriter` را نصب کنید؛ در نبود آن خروجی CSV تولید می‌شود که Excel آن را باز می‌کند.

## راه‌اندازی

```bash
cp .env.example .env        # BOT_TOKEN، WEBHOOK_SECRET و WEBHOOK_URL را تنظیم کنید
composer install
php bin/migrate.php         # (این دستور به صورت خودکار هم اجرا می‌شود)
php bin/setwebhook.php      # ثبت وبهوک و منوی دستورها
```

هاست فقط پوشه‌ی `public/` را سرو کند؛ مطمئن شوید `.env` و `storage/` از طریق وب قابل‌دسترسی نیستند.
برای استفاده از پراکسی سفارشی تلگرام، مقدار `TELEGRAM_API_BASE_URL` را در `.env` تغییر دهید؛ مقدار پیش‌فرض `https://telegram-vercel-reverse-proxy-two.vercel.app` است.
ثبت نام کامل، شماره تلفن و نشانی اختیاری است؛ از دکمهٔ «مشخصات شخصی» یا دستور `/profile` آن‌ها را وارد کنید. نام کامل در دعوت نمایش داده و اطلاعات پروفایل به‌عنوان پیش‌فرض صادرکننده در فاکتور استفاده می‌شود؛ مشخصات جداگانهٔ صادرکننده اولویت دارند. تلفن و نشانی فقط در فاکتور نمایش داده می‌شوند.

### استقرار با Docker Compose

1. فایل `.env.example` را به `.env` کپی کنید و `BOT_TOKEN`، یک `WEBHOOK_SECRET` تصادفی، `WEBHOOK_URL` و در صورت نیاز `WEBAPP_URL` را تنظیم کنید.
2. یک پراکسی HTTPS عمومی را به پورت `8080` این سرور وصل کنید. آدرس `WEBHOOK_URL` باید از اینترنت به `index.php` داخل سرویس وب برسد؛ تلگرام وبهوک HTTP یا گواهی TLS نامعتبر را نمی‌پذیرد.
3. اجرا کنید:

   ```bash
   docker compose up -d --build
   ```

   سرویس وب migrationها را اجرا می‌کند، سرویس `webhook-setup` پس از آماده‌شدن وب ثبت وبهوک و دستورهای ربات را انجام می‌دهد و سرویس `remind` هر ساعت `bin/remind.php` را اجرا می‌کند. فایل SQLite و داده‌های `storage/` در volume پایدار نگه‌داری می‌شوند. `docker compose down` این داده‌ها را حذف نمی‌کند؛ از `docker compose down -v` استفاده نکنید مگر اینکه عمداً بخواهید دیتابیس پاک شود.

   برای ثبت دوبارهٔ وبهوک یا به‌روزرسانی منوی ربات:

   ```bash
   docker compose run --rm webhook-setup
   ```

   مشاهدهٔ گزارش‌ها: `docker compose logs -f app webhook-setup remind`. اگر پورت دیگری برای پراکسی لازم است، `APP_PORT` را در `.env` تنظیم کنید.

برای اجرا بدون HTTPS یا در محیط لوکال:

```bash
php bin/poll.php
```

نصب xlswriter:

```bash
pecl install xlswriter
```

سپس `extension=xlswriter` را به `php.ini` اضافه کنید.

## استفاده

1. دستور `/start` را اجرا کنید. ربات راه‌اندازی گروه را توضیح می‌دهد؛ ربات را به گروه اضافه کنید و در تاپیک «مالی» دستور `/setgroup` را اجرا کنید.
   هر عضوی که `/setgroup` را اجرا کند، دفتر جداگانه‌ی خودش را دارد؛ سایر اعضا در همان تاپیک نادیده گرفته می‌شوند.
2. مدیریت افراد: `/person add علی` · `/person` · `/person علی` · `/person rename علی | علی رضا` · `/person del علی`
3. ثبت تراکنش: `/add علی ۲ میلیون بابت ناهار` (افزایش طلب) · `/sub علی 500 هزار بابت قبض` (کاهش طلب).
   با وارد کردن فقط `/add` یا `/sub` می‌توانید از دکمه‌های تعاملی استفاده کنید. بعد از هر ثبت، مانده‌ی نهایی نمایش داده می‌شود و امکان لغو وجود دارد.
   قالب‌های مبلغ: `2m` · `500k` · `۲ میلیون و ۵۰۰ هزار` · `2,500,000` · `1.5 میلیون`
4. گزارش: `/statement علی` (صورت‌حساب با مانده‌ی هر ردیف و تاریخ شمسی) · `/summary` · `/export [نام]` · `/undo`
5. حساب مشترک با دوست: در کارت شخص روی «🔗 لینک دعوت» بزنید. دوست دعوت را قبول می‌کند؛ او فقط همان حساب را می‌بیند و با `/paid 1m بابت …` پرداخت را اعلام می‌کند.
   هیچ تراکنشی تا تایید صاحب حساب ثبت نمی‌شود. دوست می‌تواند دفتر شخصی خودش را هم بسازد.

نکته‌ی گروه: برای ادامه‌ی مراحل تعاملی، روی پیام ربات reply کنید. این روش با روشن بودن «Privacy mode» نیز کار می‌کند. دکمه‌های پنل فقط برای کاربری که پنل را باز کرده فعال هستند.

## ساختار پروژه

معماری OOP و ماژولار:

```text
public/index.php      وبهوک ربات      public/api.php   API مینی‌اپ      public/app/   خروجی مینی‌اپ
bin/                  setwebhook · poll · migrate · remind · migrate-to-mariadb
miniapp/              پروژه‌ی Vite + Vue 3 (RTL و تم تلگرام)
src/App.php           هسته: wiring، migration، dedupe، گروه و git
src/Core/             Container · Router · Database(SQLite|MariaDB) · Migrator · EventBus · ModuleInterface
src/Api/              Kernel · ApiRouter · InitData · ApiProviderInterface
src/Telegram/         Api · Ctx · Kb
src/Repo/             Repositoryها؛ تمام دسترسی‌ها با user_id محدود می‌شوند
src/Service/          Ledger · Claim · Link · Export · Settlement · Plan · Reminder · Notifier · AccessPolicy
src/Modules/Core/     شخص‌ها، ثبت/کسر، صورت‌حساب، خروجی، دوستان و تسویه
src/Modules/Installments/  اقساط، پردازش ربات و API
tests/                smoke.php و api.php
```

قرارداد مانده: `balance > 0` یعنی طرف مقابل به من بدهکار است. تراکنش‌ها هرگز فیزیکی حذف نمی‌شوند؛ لغو با `voided_at` ثبت می‌شود.

## مینی‌اپ

- ساخت: `cd miniapp && npm i && npm run build`. خروجی در `public/app/` قرار می‌گیرد و در ریپو commit شده تا روی هاست‌های بدون Node اجرا شود.
- تنظیمات: `WEBAPP_URL=https://example.com/path/public/app/` (HTTPS اجباری است). دستور `php bin/setwebhook.php` دکمه‌ی منوی ربات را نیز تنظیم می‌کند؛ دکمه‌ی «📱 مینی‌اپ» در منوی خصوصی و دستور `/app` نیز وجود دارد.
- ورود: Telegram initData امضاشده ارسال می‌شود و سرور آن را با امضا HMAC مبتنی بر توکن ربات اعتبارسنجی می‌کند. نیازی به session یا رمز عبور نیست و هر کاربر فقط دفتر خودش را می‌بیند. از fallback hash آدرس نیز برای محیط‌هایی استفاده می‌شود که دسترسی مستقیم به telegram.org محدود است.
- ورود از مرورگر: در BotFather دستور `/setdomain` را برای ربات اجرا و دامنه‌ی HTTPS مینی‌اپ را ثبت کنید. صفحه‌ی مینی‌اپ در مرورگر دکمه‌ی رسمی Telegram Login را نشان می‌دهد؛ سرور امضای تلگرام و زمان اعتبار را بررسی و یک کوکی نشست امن و محدود به زمان صادر می‌کند.
- اشخاص سازمانی: هنگام افزودن مخاطب در مینی‌اپ «سازمان» را انتخاب کنید. از کارت سازمان برای هر عضو لینک دعوت جداگانه و یک‌بارمصرف بسازید؛ اعضا فقط همان حساب را می‌بینند و اعلام پرداختشان با تایید صاحب حساب ثبت می‌شود. از «اعضای سازمان» دسترسی هر عضو را لغو کنید.
- فاکتور سازمانی: با هر ثبت تراکنش در حساب سازمان، فاکتور پایه‌ی PDF با شماره، تاریخ، مبلغ، علت و مانده‌ی جدید ساخته و برای صاحب حساب و همه‌ی اعضای فعلی سازمان در چت خصوصی ربات ارسال می‌شود. هر دریافت‌کننده باید ربات را قبلاً در چت خصوصی `/start` کرده باشد.
- صورت‌حساب سازمان: از منوی کارت سازمان، خروجی PDF دوره‌ی جاری یا دوره‌ی بایگانی‌شده‌ی انتخاب‌شده را کنار خروجی اکسل به چت ربات بفرستید.
- توسعه‌ی لوکال: `php -S localhost:8080 -t public` و در پوشه‌ی `miniapp/` دستور `npm run dev`. در مرورگرهای خارج تلگرام، متغیرهای `API_DEV_TOKEN` در `.env` و `VITE_DEV_AUTH=<token>:<telegramId>` را تنظیم کنید؛ در production مقدار VITE_DEV_AUTH خالی بماند.

## تسویه

وقتی مانده‌ی شخصی صفر باشد، با «✅ تسویه» در مینی‌اپ، کارت شخص یا `/settle نام` می‌توانید دوره‌ی فعلی را با عنوانی مانند «تسویه آذر ۱۴۰۵» ببندید. ردیف‌ها حذف نمی‌شوند؛ صورت‌حساب و خروجی پیش‌فرض فقط ردیف‌های دوره‌ی جدید را نمایش می‌دهند. تسویه‌های قبلی همراه عنوان در مینی‌اپ (نوار دوره‌ها) و ربات («📚 تسویه‌های قبلی») قابل مشاهده و خروجی‌اند.

## اقساط

- اقساط در تب «اقساط» مینی‌اپ تعریف می‌شوند: نوع، جهت، شخص اختیاری، مبلغ هر قسط یا کل مبلغ، تعداد اقساط، اولین سررسید شمسی و اطلاعات چک در صورت نیاز.
- هر کاربر می‌تواند وام یا چک را بدون شخص ثبت کند. در صورت انتخاب شخص، مبلغ به صورت اختیاری به حساب او اضافه می‌شود و با هر پرداخت مانده به‌روز می‌شود.
- اگر شخص با لینک دعوت متصل باشد، اقساط را در مینی‌اپ و ربات می‌بیند، یادآوری دریافت می‌کند و با «✅ پرداخت کردم» اعلام پرداخت می‌کند؛ ثبت نهایی نیازمند تایید صاحب حساب است.
- Cron یادآوری:

  ```bash
  0 * * * * php /مسیر/به/bin/remind.php
  ```

  هر قسط از تعداد روزهای انتخابی قبل از سررسید تا زمان پرداخت، حداکثر یک پیام در روز و حداکثر ۱۰ بار برای صاحب حساب و طرف متصل ارسال می‌شود. زمان شروع با `REMIND_HOUR` تنظیم می‌شود (پیش‌فرض: ۹ به وقت تهران).

## MariaDB

1. در `.env` تنظیمات `DB_HOST`، `DB_PORT`، `DB_NAME`، `DB_USER` و `DB_PASS` را وارد کنید؛ پایگاه‌داده ابتدا ساخته شده و از `utf8mb4` استفاده کند.
2. مهاجرت را اجرا کنید:

   ```bash
   php bin/migrate-to-mariadb.php --dry-run
   php bin/migrate-to-mariadb.php
   ```

   اسکیما ساخته می‌شود، داده‌ها با همان شناسه‌ها کپی می‌شوند و تعداد ردیف‌ها و مجموع مبالغ مقایسه می‌شوند؛ فایل SQLite دست‌نخورده می‌ماند.
3. مقدار `DB_DRIVER=mariadb` را در `.env` تنظیم کنید.

## توسعه

- ماژول جدیدی مانند فاکتور یا پلن فروش، کلاس `ModuleInterface` را پیاده کند و migrationها و handler/listenerها را ثبت کند؛ سپس ماژول را به `App::modules()` اضافه کنید.
- تراکنش‌ها ستون‌های `ref_type/ref_id` دارند تا به فاکتور وصل شوند؛ پول فقط از طریق `LedgerService::record()` عبور کند.
- رویدادها: `tx.recorded`، `tx.voided`، `claim.*`، `settlement.created`، `plan.created` و `installment.paid/claimed/rejected`.
- برای محدودیت پلن فروش از ستون‌های `users.plan/plan_expires_at` و شرط دسترسی در `AccessPolicy` استفاده کنید.
- ماژول‌های مینی‌اپ `ApiProviderInterface` را پیاده می‌کنند و JSON routeهای خود را روی `public/api.php` ثبت می‌کنند.
- SQL برای SQLite نوشته می‌شود؛ `Database::translate()` اختلاف‌های SQL و مایگریشن‌های MariaDB را مدیریت می‌کند.
- `ALLOWED_USERS` در `.env` دسترسی را به شناسه‌های مشخص محدود می‌کند؛ دوست دعوت‌شده همیشه مجاز است.

## تست

```bash
php tests/smoke.php          # جریان‌های ربات با Telegram جعلی
php tests/api.php            # API مینی‌اپ، auth، تسویه و اقساط
TEST_DB=mysql TEST_DB_NAME=tgl_test TEST_DB_USER=tg TEST_DB_PASS=… php tests/api.php
```

</div>

---

# English

A personal ledger for debts and receivables with other people, in a private chat or private Telegram group topics. Each user's ledger is completely isolated.

## Requirements

- PHP 8.1 or newer
- PHP extensions: `pdo_sqlite`, `curl`, `mbstring`
- Optional `xlswriter` extension for native `.xlsx` output; CSV export is used automatically when it is unavailable

## Setup

```bash
cp .env.example .env        # Configure BOT_TOKEN, WEBHOOK_SECRET, WEBHOOK_URL, and WEBAPP_URL
php bin/migrate.php         # May also run automatically
php bin/setwebhook.php      # Register the webhook and bot command menu
```

The host should serve only the `public/` directory, or at minimum must prevent public access to `.env` and `storage/`.
To use a custom Telegram proxy, set `TELEGRAM_API_BASE_URL` in `.env`; the default is `https://telegram-vercel-reverse-proxy-two.vercel.app`.
Full name, phone number, and address are optional. Set or edit them with the “Personal details” button or `/profile`; the full name appears in invitations and is the default invoice issuer name, while phone and address are invoice defaults. Explicit issuer details take precedence, and phone/address are never shown in invitations.

### Docker Compose deployment

1. Copy `.env.example` to `.env` and set `BOT_TOKEN`, a random `WEBHOOK_SECRET`, `WEBHOOK_URL`, and optionally `WEBAPP_URL`.
2. Point a public HTTPS reverse proxy at port `8080` on this server. `WEBHOOK_URL` must resolve externally to the app's `index.php`; Telegram does not accept plain HTTP or an invalid TLS certificate.
3. Start the stack:

   ```bash
   docker compose up -d --build
   ```

   The web service runs migrations, `webhook-setup` registers the webhook and bot commands after the app is healthy, and `remind` runs `bin/remind.php` hourly. SQLite and `storage/` persist in a named volume. `docker compose down` keeps the data; `docker compose down -v` deletes it.

   To register the webhook again or refresh the bot menu, run `docker compose run --rm webhook-setup`. View logs with `docker compose logs -f app webhook-setup remind`. Set `APP_PORT` in `.env` to change the port used by the reverse proxy.

To run without HTTPS or in a local environment:

```bash
php bin/poll.php
```

Install xlswriter with:

```bash
pecl install xlswriter
```

Then add `extension=xlswriter` to `php.ini`.

## Usage

1. Run `/start`. The bot explains group setup. Add it to a group and run `/setgroup` in the finance topic.
   Every member who runs `/setgroup` has an independent ledger; other members in that topic are ignored.
2. Manage people: `/person add Alice` · `/person` · `/person Alice` · `/person rename Alice | Alicia` · `/person del Alice`
3. Record transactions: `/add Alice 20 USD for lunch` (increase receivable) · `/sub Alice 5 USD for utilities` (decrease receivable).
   Running `/add` or `/sub` alone opens the interactive buttons. The final balance is shown after every transaction, with an undo button.
   Supported amounts include `2m`, `500k`, `2,500,000`, and `1.5 million`.
4. Reports: `/statement Alice` (balance for each row and Persian date) · `/summary` · `/export [name]` · `/undo`
5. Shared account with a friend: open a person's card and select **🔗 Invite link**. The friend accepts the invitation, sees that one shared account, and reports a payment with `/paid 1m for …`.
   Nothing is added to the ledger until the account owner approves it. The friend can also maintain a separate personal ledger.

In groups, reply to the bot's message to continue interactive steps. This works with Privacy mode enabled. Panel buttons are active only for the user who opened the panel.

## Project Structure

OOP and modular architecture:

```text
public/index.php      Bot webhook          public/api.php   Mini-app API
public/app/           Mini-app build
bin/                  setwebhook · poll · migrate · remind · migrate-to-mariadb
miniapp/              Vite + Vue 3 project (RTL and Telegram theme)
src/App.php           Core: wiring, migrations, update dedupe, and group handling
src/Core/             Container · Router · Database (SQLite|MariaDB) · Migrator · EventBus
src/Api/              Kernel · ApiRouter · InitData · ApiProviderInterface
src/Telegram/         Api · Ctx · Kb
src/Repo/             Data repositories; all queries are scoped by user_id
src/Service/          Ledger · Claim · Link · Export · Settlement · Plan · Reminder · Notifier · AccessPolicy
src/Modules/Core/     People, additions/subtractions, statements, exports, friends, and settlements
src/Modules/Installments/  Installments bot handlers and API
tests/                smoke.php (bot) · api.php (mini-app, settlements, and installments)
```

Balance convention: `balance > 0` means the other person owes the account owner. Transactions are never physically deleted; cancellation sets `voided_at`.

## Mini-App

- Build: `cd miniapp && npm i && npm run build`. Output goes to `public/app/` and is committed so hosts without Node.js can serve it.
- Configuration: set `WEBAPP_URL=https://your-domain/path/public/app/` (HTTPS is required). `php bin/setwebhook.php` also configures the bot menu. The **📱 Mini-App** button is available in the private-chat menu, along with `/app`.
- Login: Telegram sends signed initData, and the server validates it with an HMAC signature derived from the bot token. No session or password is needed, and each user sees only their own ledger. Address-hash fallback is supported when direct access to telegram.org is unavailable.
- Browser login: register the mini-app's HTTPS domain with BotFather using `/setdomain`. When opened in a regular browser, the app displays Telegram's official Login Widget. The server verifies Telegram's signature and timestamp, then issues a short-lived secure session cookie.
- Organizations: choose **Organization** when adding a contact in the mini-app. Create a separate one-time invitation link for each member. Members can view that organization's account and submit payment claims for the owner to approve. The owner can mark any connected member as a **trusted person** to let them directly add or subtract amounts and issue invoices. Personal accounts can also grant this access to a connected friend. Manage trusted access from the account's options; removing a member or disconnecting a friend revokes it.
- Local development: run `php -S localhost:8080 -t public`, then `npm run dev` in `miniapp/`. For browsers outside Telegram, configure `API_DEV_TOKEN` in `.env` and `VITE_DEV_AUTH=<token>:<telegramId>`; leave `VITE_DEV_AUTH` empty in production.

## Settlements

When a person's balance reaches zero, use **✅ Settlement** in the mini-app, in the person's card, or `/settle Name` to close the current period with a title such as “November 2026 Settlement.” Rows are retained. Statements and exports include only rows from the new period by default. Previous settlements remain available by title in the mini-app period bar and through **📚 Previous settlements** in the bot.

## Installments

- Define installment plans in the mini-app's **Installments** tab: type, direction (I am owed / I owe), optional person, amount per installment or total amount, count, and first Persian due date. Check/cheque details can also be recorded.
- A user can create a loan or check without selecting a person. When a person is selected, the plan is optionally linked to that person's account and each payment updates the balance.
- When the person is connected through an invitation, they can view the plan in the mini-app or bot, receive reminders, and report payment with **✅ I paid**. The account owner must approve it before the ledger is updated.
- Reminder cron:

  ```bash
  0 * * * * php /path/to/bin/remind.php
  ```

  From the configured number of days before each due date until payment, the bot sends at most one inline-button message per day and at most ten reminders to the owner and linked person. The start hour is controlled by `REMIND_HOUR` (default: 09, Tehran time).

## MariaDB

1. Configure `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASS` in `.env`. The database must already exist and use `utf8mb4`.
2. Run the migration:

   ```bash
   php bin/migrate-to-mariadb.php --dry-run
   php bin/migrate-to-mariadb.php
   ```

   The schema is created, data is copied with the original IDs, and row counts and totals are compared. The SQLite file remains unchanged.
3. Set `DB_DRIVER=mariadb` in `.env`.

## Development

- A new module (invoice, sales plan, and so on) should implement `ModuleInterface`, register migrations and handlers/listeners, and be added to `App::modules()`.
- Transactions use `ref_type/ref_id` to link to invoices and other records. Money should pass only through `LedgerService::record()`.
- Events include `tx.recorded`, `tx.voided`, `claim.*`, `settlement.created`, `plan.created`, and `installment.paid/claimed/rejected`.
- Sales-plan fields are prepared in `users.plan/plan_expires_at`; access rules belong in `AccessPolicy`.
- Mini-app modules implement `ApiProviderInterface` and register their JSON routes in `public/api.php`.
- SQL is written for SQLite; `Database::translate()` converts dialect differences, and migrations can use `['sqlite'=>…, 'mysql'=>…]`.
- `ALLOWED_USERS` in `.env` restricts access to listed Telegram IDs. An invited friend is always authorized.

## Tests

```bash
php tests/smoke.php          # Bot flows with a fake Telegram API
php tests/api.php            # Mini-app auth, isolation, settlements, installments, and reminders
TEST_DB=mysql TEST_DB_NAME=tgl_test TEST_DB_USER=tg TEST_DB_PASS=… php tests/api.php
```

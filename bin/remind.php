<?php
declare(strict_types=1);

// Installment reminders. Add to cron (hourly is fine; reminders go out after REMIND_HOUR, Tehran time, once a day per installment):
//   0 * * * *  php /path/to/tgledger/bin/remind.php
//   php bin/remind.php --force   → ignore REMIND_HOUR (testing)
require __DIR__ . '/../bootstrap.php';

$app = App\App::boot(APP_ROOT);
$r = $app->di->get(App\Service\ReminderService::class)->run(null, in_array('--force', $argv, true));
echo "reminded {$r['parts']} installment(s), {$r['sent']} message(s)\n";

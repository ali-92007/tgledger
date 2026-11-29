<?php
declare(strict_types=1);

namespace App\Service;

use App\Repo\ContactRepo;
use App\Repo\UserRepo;
use App\Support\Jalali;
use App\Support\Money;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

final class OrganizationInvoiceService
{
    public function __construct(
        private ContactRepo $contacts,
        private UserRepo $users,
        private Notifier $notifier,
        private string $dir
    ) {
    }

    /** @param array<string,mixed> $transaction */
    public function send(array $transaction): void
    {
        $contact = $this->contacts->raw((int)$transaction['contact_id']);
        if ($contact === null || $contact['contact_type'] !== 'organization'
            || $contact['archived_at'] !== null || (int)$contact['user_id'] !== (int)$transaction['user_id']) {
            return;
        }

        $ownerId = (int)$transaction['user_id'];
        $members = $this->contacts->membersForOwner($ownerId, (int)$contact['id']);
        $owner = UserRepo::displayName($this->users->find($ownerId));
        $memberNames = array_map(
            static fn(array $member): string => UserRepo::displayName($member),
            $members
        );
        $txId = (int)$transaction['tx_id'];
        $filename = 'organization-invoice-' . $txId . '.pdf';
        $path = rtrim($this->dir, '/') . '/' . $filename;
        try {
            $this->render($path, $transaction, (string)$contact['name'], $owner, $memberNames);
            $recipients = array_values(array_unique(array_merge(
                [$ownerId],
                $this->contacts->shareRecipients((int)$contact['id'])
            )));
            $caption = 'فاکتور سازمان ' . $this->escape((string)$contact['name'])
                . ' · شماره ' . str_pad((string)$txId, 8, '0', STR_PAD_LEFT);
            foreach ($recipients as $recipientId) {
                $this->notifier->sendDocument($recipientId, $path, $filename, $caption);
            }
        } finally {
            if (is_file($path) && !unlink($path)) {
                throw new \RuntimeException('Could not remove temporary organization invoice.');
            }
        }
    }

    /** @param array<string,mixed> $transaction @param list<string> $memberNames */
    private function render(string $path, array $transaction, string $organization, string $owner, array $memberNames): void
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Could not create organization invoice directory.');
        }
        if (!is_writable($this->dir)) {
            throw new \RuntimeException('Organization invoice directory is not writable.');
        }

        $txId = (int)$transaction['tx_id'];
        $amount = Money::format((int)$transaction['amount']);
        $type = (string)$transaction['type'];
        $action = $type === 'add' ? 'افزایش طلب از سازمان' : 'کاهش طلب از سازمان';
        $delta = $type === 'add' ? (int)$transaction['amount'] : -(int)$transaction['amount'];
        $balanceAfter = (int)$transaction['balance'];
        $balanceBefore = $balanceAfter - $delta;
        $reason = $transaction['reason'] === null || $transaction['reason'] === ''
            ? '—'
            : $this->escape((string)$transaction['reason']);
        $members = $memberNames === []
            ? 'هنوز عضوی به سازمان دعوت نشده است'
            : implode('، ', array_map($this->escape(...), $memberNames));
        $number = 'ORG-' . str_pad((string)$txId, 8, '0', STR_PAD_LEFT);
        $date = Jalali::dateTime(time());
        $balanceBeforeText = $this->balanceText($balanceBefore);
        $balanceAfterText = $this->balanceText($balanceAfter);

        $html = '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><style>
            body { font-family: dejavusans; color: #172b4d; font-size: 11pt; }
            .top { background-color: #17345c; color: #ffffff; padding: 18px 22px; }
            .title { font-size: 20pt; font-weight: bold; }
            .muted { color: #65758b; font-size: 9pt; }
            .meta { width: 100%; margin-top: 16px; }
            .meta td { padding: 8px 10px; }
            .meta-cell { width: 50%; border-bottom: 1px solid #e6ebf0; }
            .label { color: #65758b; font-size: 9pt; }
            .details td { padding: 7px 0; }
            .details .label { width: 32%; }
            .amount { background-color: #eef7f5; border-right: 4px solid #16877b; padding: 14px; margin: 18px 0; }
            .amount-value { color: #126a63; font-size: 19pt; font-weight: bold; }
            .section { margin-top: 18px; font-size: 12pt; font-weight: bold; }
            .box { background-color: #f5f7fa; padding: 12px 14px; }
            .foot { color: #65758b; font-size: 8pt; border-top: 1px solid #dfe5ec; padding-top: 10px; margin-top: 26px; }
            </style></head><body>
            <table width="100%" cellpadding="0" cellspacing="0"><tr><td class="top">
                <div class="title">فاکتور ثبت سازمانی</div>
                <div>رسید داخلی تراکنش در دفتر حساب</div>
            </td></tr></table>
            <table class="meta" width="100%" cellpadding="0" cellspacing="0">
                <tr>
                    <td class="meta-cell"><span class="label">شماره فاکتور</span><br><b dir="ltr">' . $number . '</b></td>
                    <td class="meta-cell"><span class="label">تاریخ صدور</span><br><b>' . $this->escape($date) . '</b></td>
                </tr>
                <tr>
                    <td class="meta-cell"><span class="label">شماره ثبت</span><br><b dir="ltr">#' . $txId . '</b></td>
                    <td class="meta-cell"><span class="label">سازمان</span><br><b>' . $this->escape($organization) . '</b></td>
                </tr>
                <tr><td colspan="2"><span class="label">ثبت‌کننده</span><br><b>' . $this->escape($owner) . '</b></td></tr>
            </table>
            <div class="amount">
                <div>' . $action . '</div>
                <div class="amount-value">' . $amount . ' تومان</div>
            </div>
            <div class="section">جزئیات تراکنش</div>
            <table class="meta details" cellpadding="0" cellspacing="0">
                <tr><td class="label">نوع ثبت</td><td colspan="3">' . $action . '</td></tr>
                <tr><td class="label">علت / شرح</td><td colspan="3">' . $reason . '</td></tr>
                <tr><td class="label">مانده پیش از ثبت</td><td colspan="3">' . $balanceBeforeText . '</td></tr>
                <tr><td class="label">مانده پس از ثبت</td><td colspan="3"><b>' . $balanceAfterText . '</b></td></tr>
            </table>
            <div class="section">اعضای دریافت‌کننده</div>
            <div class="box">' . $this->escape($owner) . ' · مالک حساب<br>' . $members . '</div>
            <div class="foot">این فایل رسید داخلی ثبت در دفتر حساب است و جایگزین فاکتور رسمی مالیاتی یا رسید بانکی نیست.</div>
            </body></html>';

        $pdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'default_font' => 'dejavusans',
            'tempDir' => sys_get_temp_dir(),
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);
        $pdf->SetDirectionality('rtl');
        $pdf->SetTitle('فاکتور ' . $number);
        $pdf->WriteHTML($html);
        $pdf->Output($path, Destination::FILE);
    }

    private function balanceText(int $balance): string
    {
        if ($balance > 0) {
            return Money::format($balance) . ' تومان · طلب از سازمان';
        }
        if ($balance < 0) {
            return Money::format($balance) . ' تومان · بدهی به سازمان';
        }
        return 'تسویه';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

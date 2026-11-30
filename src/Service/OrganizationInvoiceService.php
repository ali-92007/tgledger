<?php
declare(strict_types=1);

namespace App\Service;

use App\Export\PdfFonts;
use App\Repo\ContactRepo;
use App\Repo\TransactionRepo;
use App\Repo\UserRepo;
use App\Support\Jalali;
use App\Support\Money;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

final class OrganizationInvoiceService
{
    public function __construct(
        private ContactRepo $contacts,
        private TransactionRepo $transactions,
        private UserRepo $users,
        private Notifier $notifier,
        private string $dir,
        private ?string $btitrFontPath = null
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
        $balanceBefore = (int)$transaction['balance']
            - ((string)$transaction['type'] === 'add' ? (int)$transaction['amount'] : -(int)$transaction['amount']);
        $previousInvoiceNumber = null;
        if ($balanceBefore !== 0) {
            $previousId = $this->transactions->previousIdForContact((int)$contact['id'], $txId);
            if ($previousId !== null) {
                $previousInvoiceNumber = 'ORG-' . str_pad((string)$previousId, 8, '0', STR_PAD_LEFT);
            }
        }
        $filename = 'organization-invoice-' . $txId . '.pdf';
        $path = rtrim($this->dir, '/') . '/' . $filename;
        try {
            $this->render(
                $path,
                $transaction,
                (string)$contact['name'],
                $owner,
                $memberNames,
                (string)($contact['invoice_note'] ?? ''),
                $previousInvoiceNumber
            );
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
    private function render(
        string $path,
        array $transaction,
        string $organization,
        string $owner,
        array $memberNames,
        string $defaultInvoiceNote,
        ?string $previousInvoiceNumber
    ): void {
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
        $reason = trim((string)($transaction['reason'] ?? ''));
        $invoiceNote = trim((string)($transaction['invoice_note'] ?? ''));
        if ($invoiceNote === '') {
            $invoiceNote = trim($defaultInvoiceNote);
        }
        $members = $memberNames === []
            ? 'هنوز عضوی به سازمان دعوت نشده است'
            : implode('، ', array_map($this->escape(...), $memberNames));
        $number = 'ORG-' . str_pad((string)$txId, 8, '0', STR_PAD_LEFT);
        $date = Jalali::dateTime((int)($transaction['created_at'] ?? time()));
        $balanceBeforeText = $this->balanceText($balanceBefore);
        $balanceAfterText = $this->balanceText($balanceAfter);

        $html = '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><style>
            body { font-family: vazirmatn; color: #263445; font-size: 9pt; }
            .top { border-bottom: 4px solid #d88a4e; padding: 8px 0 14px; }
            .title { font-family: btitr; color: #17345c; font-size: 20pt; text-align: center; }
            .subtitle, .muted { color: #65758b; font-size: 8pt; text-align: center; }
            .meta { width: 100%; margin-top: 14px; }
            .meta td { width: 50%; padding: 6px 9px; }
            .meta-cell { border-bottom: 1px solid #dfe5ec; }
            .label { color: #65758b; font-size: 8pt; }
            .party { width: 100%; margin-top: 14px; border-collapse: collapse; }
            .party td { width: 50%; border: 1px solid #dfe5ec; background: #f5f7fa; padding: 9px 12px; line-height: 1.8; }
            .section { font-family: btitr; color: #17345c; margin: 16px 0 7px; font-size: 12pt; }
            .items { width: 100%; border-collapse: collapse; }
            .items th { background: #f0f0f0; border: 1px solid #dfdfdf; padding: 8px 4px; font-size: 8pt; }
            .items td { border: 1px solid #dfdfdf; padding: 10px 5px; text-align: center; }
            .items .description { text-align: right; }
            .notes { background: #f7f8fa; border-right: 3px solid #d88a4e; padding: 9px 12px; line-height: 1.8; }
            .totals { width: 48%; margin: 12px 0 0 auto; border-collapse: collapse; }
            .totals td { border: 1px solid #dfdfdf; padding: 7px; text-align: center; }
            .grand td { background: #f0f0f0; font-weight: bold; }
            .balance { margin-top: 12px; background: #eef7f5; border-right: 3px solid #16877b; padding: 9px 12px; }
            .signatures { width: 100%; margin-top: 24px; text-align: center; }
            .signatures td { width: 50%; padding: 12px; }
            .foot { color: #65758b; font-size: 7.5pt; border-top: 1px solid #dfe5ec; padding-top: 8px; margin-top: 14px; text-align: center; }
            </style></head><body>
            <table width="100%" cellpadding="0" cellspacing="0"><tr><td class="top">
                <div class="title">فاکتور ثبت سازمانی</div>
                <div class="subtitle">رسید داخلی تراکنش در دفتر حساب</div>
            </td></tr></table>
            <table class="meta" width="100%" cellpadding="0" cellspacing="0">
                <tr>
                    <td class="meta-cell"><span class="label">شماره فاکتور</span><br><b dir="ltr">' . $number . '</b></td>
                    <td class="meta-cell"><span class="label">تاریخ صدور</span><br><b>' . $this->escape($date) . '</b></td>
                </tr>
                <tr>
                    <td class="meta-cell"><span class="label">شماره ثبت</span><br><b dir="ltr">#' . $txId . '</b></td>
                    <td class="meta-cell"><span class="label">نوع ثبت</span><br><b>' . $action . '</b></td>
                </tr>
            </table>
            <table class="party" cellpadding="0" cellspacing="0"><tr>
                <td><b>خریدار / حساب</b><br>' . $this->escape($organization) . '<br><span class="label">تعداد اعضا: ' . count($memberNames) . '</span></td>
                <td><b>ثبت‌کننده</b><br>' . $this->escape($owner) . '<br><span class="label">حساب صادرکننده: ' . $this->escape($owner) . '</span></td>
            </tr></table>
            <div class="section">شرح خدمات / تراکنش</div>
            <table class="items" cellpadding="0" cellspacing="0"><thead><tr>
                <th style="width:8%">ردیف</th><th>شرح</th><th style="width:10%">تعداد</th>
                <th style="width:20%">قیمت واحد (تومان)</th><th style="width:20%">جمع کل (تومان)</th>
            </tr></thead><tbody><tr>
                <td>۱</td><td class="description"><b>' . $action . '</b>'
                    . ($reason !== '' ? '<br><span class="muted">' . $this->escapeWithBreaks($reason) . '</span>' : '')
                    . '</td><td>۱</td><td>' . $amount . '</td><td><b>' . $amount . '</b></td>
            </tr></tbody></table>
            <table class="totals" cellpadding="0" cellspacing="0">
                <tr class="grand"><td>مبلغ ثبت‌شده</td><td>' . $amount . ' تومان</td></tr>
            </table>
            ' . ($invoiceNote !== ''
                ? '<div class="section">توضیحات فاکتور</div><div class="notes">' . $this->escapeWithBreaks($invoiceNote) . '</div>'
                : '') . '
            <div class="balance"><b>مانده پیش از ثبت:</b> ' . $balanceBeforeText
                . ($previousInvoiceNumber !== null
                    ? '<br><b>شماره فاکتور قبلی:</b> <span dir="ltr">' . $this->escape($previousInvoiceNumber) . '</span>'
                    : '')
                . ' &nbsp;&nbsp; <b>مانده پس از ثبت:</b> ' . $balanceAfterText . '</div>
            <div class="section">اعضای دریافت‌کننده</div>
            <div class="notes">' . $this->escape($owner) . ' · مالک حساب<br>' . $members . '</div>
            <table class="signatures"><tr>
                <td>امضای ثبت‌کننده<br><br>____________________</td>
                <td>امضای نماینده سازمان<br><br>____________________</td>
            </tr></table>
            <div class="foot">این فایل رسید داخلی ثبت در دفتر حساب است و جایگزین فاکتور رسمی مالیاتی یا رسید بانکی نیست.</div>
            </body></html>';

        $options = PdfFonts::options($this->btitrFontPath);
        $options['format'] = 'A4';
        $pdf = new Mpdf($options);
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

    private function escapeWithBreaks(string $value): string
    {
        return nl2br($this->escape($value), false);
    }
}

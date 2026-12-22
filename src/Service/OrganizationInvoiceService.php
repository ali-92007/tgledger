<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\Database;
use App\Export\PdfFonts;
use App\Repo\ContactRepo;
use App\Repo\IssuerProfileRepo;
use App\Repo\TransactionRepo;
use App\Repo\UserRepo;
use App\Support\Jalali;
use App\Support\Money;
use App\Support\UserError;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

final class OrganizationInvoiceService
{
    public function __construct(
        private Database $db,
        private ContactRepo $contacts,
        private TransactionRepo $transactions,
        private IssuerProfileRepo $issuerProfiles,
        private LedgerService $ledger,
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
        [$issuerName, $issuerProfile] = $this->issuerDetails($ownerId);
        $memberNames = array_map(
            static fn(array $member): string => UserRepo::displayName($member),
            $members
        );
        $txId = (int)$transaction['tx_id'];
        $balanceBefore = (int)$transaction['balance']
            - ((string)$transaction['type'] === 'add' ? (int)$transaction['amount'] : -(int)$transaction['amount']);
        $previousInvoiceNumber = $balanceBefore !== 0
            ? $this->previousInvoiceNumber((int)$contact['id'], $txId)
            : null;
        $filename = 'organization-invoice-' . $txId . '.pdf';
        $path = rtrim($this->dir, '/') . '/' . $filename;
        try {
            $this->render(
                $path,
                $transaction,
                (string)$contact['name'],
                $issuerName,
                $memberNames,
                (string)($contact['invoice_note'] ?? ''),
                $previousInvoiceNumber,
                $contact,
                $issuerProfile
            );
            $recipients = array_values(array_unique(array_merge(
                [$ownerId],
                $this->contacts->shareRecipients((int)$contact['id'])
            )));
            $caption = 'فاکتور ' . $this->escape($issuerName) . ' برای ' . $this->escape((string)$contact['name'])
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

    /**
     * @param list<array<string,mixed>> $items
     * @return array{invoice_no:string,total:int,discount_total:int,balance:int,tx_id:int}
     */
    public function create(
        int $userId,
        int $contactId,
        array $items,
        ?string $invoiceNote = null,
        ?int $createdBy = null
    ): array
    {
        $contact = $this->contacts->find($userId, $contactId);
        if ($contact === null || $contact['contact_type'] !== 'organization') {
            throw new UserError('صدور فاکتور فقط برای سازمان‌های خودت ممکن است.');
        }
        if (count($items) < 1 || count($items) > 50) {
            throw new UserError('فاکتور باید بین ۱ تا ۵۰ قلم داشته باشد.');
        }

        $invoiceItems = [];
        $subtotal = 0;
        $discountTotal = 0;
        $total = 0;
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                throw new UserError('هر قلم فاکتور باید یک شیء معتبر باشد.');
            }
            $rawDescription = $item['description'] ?? null;
            $rawQuantity = $item['quantity'] ?? null;
            $rawUnitPrice = $item['unit_price'] ?? null;
            $rawDiscountPercent = $item['discount_percent'] ?? 0;
            if (!is_string($rawDescription)) {
                throw new UserError('شرح هر قلم باید متن باشد.');
            }
            $description = trim($rawDescription);
            $quantity = is_int($rawQuantity) || is_string($rawQuantity)
                ? filter_var($rawQuantity, FILTER_VALIDATE_INT)
                : false;
            $unitPrice = is_int($rawUnitPrice) || is_string($rawUnitPrice)
                ? filter_var($rawUnitPrice, FILTER_VALIDATE_INT)
                : false;
            $discountPercent = is_int($rawDiscountPercent) || is_string($rawDiscountPercent)
                ? filter_var($rawDiscountPercent, FILTER_VALIDATE_INT)
                : false;
            if ($description === '' || mb_strlen($description) > 200) {
                throw new UserError('شرح هر قلم باید بین ۱ تا ۲۰۰ نویسه باشد.');
            }
            if ($quantity === false || $quantity < 1 || $quantity > 100000) {
                throw new UserError('تعداد هر قلم باید بین ۱ تا ۱۰۰٬۰۰۰ باشد.');
            }
            if ($unitPrice === false || $unitPrice < 1 || $unitPrice > intdiv(LedgerService::MAX_AMOUNT, $quantity)) {
                throw new UserError('قیمت واحد نامعتبر یا بیش از حد مجاز است.');
            }
            if ($discountPercent === false || $discountPercent < 0 || $discountPercent > 99) {
                throw new UserError('درصد تخفیف هر قلم باید بین صفر تا ۹۹ باشد.');
            }
            $lineSubtotal = $quantity * $unitPrice;
            $lineDiscount = intdiv($lineSubtotal * $discountPercent + 50, 100);
            $lineTotal = $lineSubtotal - $lineDiscount;
            if ($subtotal > LedgerService::MAX_AMOUNT - $lineSubtotal
                || $discountTotal > LedgerService::MAX_AMOUNT - $lineDiscount
                || $total > LedgerService::MAX_AMOUNT - $lineTotal) {
                throw new UserError('مجموع مبلغ فاکتور از سقف مجاز بیشتر است.');
            }
            $subtotal += $lineSubtotal;
            $discountTotal += $lineDiscount;
            $total += $lineTotal;
            $invoiceItems[] = [
                'position' => $index + 1,
                'description' => $description,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'discount_percent' => $discountPercent,
                'subtotal' => $lineSubtotal,
                'discount_amount' => $lineDiscount,
                'total' => $lineTotal,
            ];
        }

        if ($total < 1) {
            throw new UserError('مبلغ نهایی فاکتور باید بیشتر از صفر باشد.');
        }
        $invoiceNote = trim(str_replace(["\r\n", "\r"], "\n", (string)$invoiceNote));
        if (mb_strlen($invoiceNote) > 1000) {
            throw new UserError('توضیحات فاکتور حداکثر ۱۰۰۰ نویسه باشد.');
        }
        if ($invoiceNote === '') {
            $invoiceNote = trim((string)($contact['invoice_note'] ?? ''));
        }

        $previousId = $this->transactions->latestIdForContact($contactId);
        $previousInvoiceNumber = $previousId === null
            ? null
            : $this->previousInvoiceNumber($contactId, PHP_INT_MAX);
        $createdAt = time();
        $invoice = $this->db->transaction(function () use (
            $userId,
            $createdBy,
            $contactId,
            $invoiceItems,
            $invoiceNote,
            $subtotal,
            $discountTotal,
            $total,
            $createdAt
        ): array {
            $invoiceId = $this->db->insert(
                'INSERT INTO organization_invoices
                    (user_id, contact_id, invoice_no, tx_id, subtotal, discount_total, total, invoice_note, created_at)
                 VALUES (?, ?, NULL, NULL, ?, ?, ?, ?, ?)',
                [$userId, $contactId, $subtotal, $discountTotal, $total, $invoiceNote === '' ? null : $invoiceNote, $createdAt]
            );
            $invoiceNo = 'ORG-INV-' . str_pad((string)$invoiceId, 8, '0', STR_PAD_LEFT);
            $this->db->exec('UPDATE organization_invoices SET invoice_no = ? WHERE id = ?', [$invoiceNo, $invoiceId]);

            $tx = $this->ledger->record(
                $userId,
                $contactId,
                'add',
                $total,
                'فاکتور سازمانی ' . $invoiceNo,
                'invoice',
                createdBy: $createdBy ?? $userId
            );
            $this->db->exec('UPDATE organization_invoices SET tx_id = ? WHERE id = ?', [$tx['id'], $invoiceId]);
            foreach ($invoiceItems as $item) {
                $this->db->exec(
                    'INSERT INTO organization_invoice_items
                        (invoice_id, position, description, quantity, unit_price, discount_percent, subtotal, discount_amount, total)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $invoiceId, $item['position'], $item['description'], $item['quantity'], $item['unit_price'],
                        $item['discount_percent'], $item['subtotal'], $item['discount_amount'], $item['total'],
                    ]
                );
            }
            return ['id' => $invoiceId, 'invoice_no' => $invoiceNo, 'tx_id' => $tx['id'], 'balance' => $tx['balance']];
        });

        $this->sendItemized(
            $contact,
            $userId,
            $invoice,
            $invoiceItems,
            $subtotal,
            $discountTotal,
            $total,
            $invoiceNote,
            $previousInvoiceNumber,
            $createdAt
        );
        return [
            'invoice_no' => $invoice['invoice_no'],
            'total' => $total,
            'discount_total' => $discountTotal,
            'balance' => (int)$invoice['balance'],
            'tx_id' => (int)$invoice['tx_id'],
        ];
    }

    /**
     * @param array<string,mixed> $contact
     * @param array{id:int,invoice_no:string,tx_id:int,balance:int} $invoice
     * @param list<array<string,mixed>> $items
     */
    private function sendItemized(
        array $contact,
        int $userId,
        array $invoice,
        array $items,
        int $subtotal,
        int $discountTotal,
        int $total,
        string $invoiceNote,
        ?string $previousInvoiceNumber,
        int $createdAt
    ): void {
        $members = $this->contacts->membersForOwner($userId, (int)$contact['id']);
        [$issuerName, $issuerProfile] = $this->issuerDetails($userId);
        $memberNames = array_map(static fn(array $member): string => UserRepo::displayName($member), $members);
        $filename = 'organization-invoice-' . $invoice['invoice_no'] . '.pdf';
        $path = rtrim($this->dir, '/') . '/' . $filename;
        try {
            $this->renderItemized(
                $path,
                $contact,
                $invoice,
                $items,
                $subtotal,
                $discountTotal,
                $total,
                $invoiceNote,
                $previousInvoiceNumber,
                $createdAt,
                $issuerName,
                $memberNames,
                $issuerProfile
            );
            $recipients = array_values(array_unique(array_merge(
                [$userId],
                $this->contacts->shareRecipients((int)$contact['id'])
            )));
            foreach ($recipients as $recipientId) {
                $this->notifier->sendDocument(
                    $recipientId,
                    $path,
                    $filename,
                    'فاکتور ' . $this->escape($issuerName) . ' برای ' . $this->escape((string)$contact['name'])
                    . ' · ' . $invoice['invoice_no']
                );
            }
        } finally {
            if (is_file($path) && !unlink($path)) {
                throw new \RuntimeException('Could not remove temporary organization invoice.');
            }
        }
    }

    /**
     * @param array<string,mixed> $contact
     * @param array{id:int,invoice_no:string,tx_id:int,balance:int} $invoice
     * @param list<array<string,mixed>> $items
     * @param list<string> $memberNames
     */
    private function renderItemized(
        string $path,
        array $contact,
        array $invoice,
        array $items,
        int $subtotal,
        int $discountTotal,
        int $total,
        string $invoiceNote,
        ?string $previousInvoiceNumber,
        int $createdAt,
        string $owner,
        array $memberNames,
        array $issuerProfile
    ): void {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Could not create organization invoice directory.');
        }
        if (!is_writable($this->dir)) {
            throw new \RuntimeException('Organization invoice directory is not writable.');
        }
        $itemRows = '';
        foreach ($items as $item) {
            $itemRows .= '<tr><td>' . $item['position'] . '</td><td class="description">'
                . $this->escape((string)$item['description']) . '</td><td>' . Money::format((int)$item['quantity'])
                . '</td><td>' . Money::format((int)$item['unit_price']) . '</td><td>'
                . (int)$item['discount_percent'] . '٪</td><td>' . Money::format((int)$item['discount_amount'])
                . '</td><td>' . Money::format((int)$item['total']) . '</td></tr>';
        }
        $balanceBefore = (int)$invoice['balance'] - $total;
        $memberText = $memberNames === []
            ? 'هنوز عضوی به سازمان دعوت نشده است'
            : implode('، ', array_map($this->escape(...), $memberNames));
        $number = $this->escape((string)$invoice['invoice_no']);
        $html = '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><style>
            body, td, th { font-family: vazirmatn; color: #263445; font-size: 9pt; }
            .top { border-bottom: 4px solid #d88a4e; padding: 8px 0 14px; }
            .title, .section { font-family: btitr; color: #17345c; }
            .title { font-size: 20pt; text-align: center; }
            .subtitle, .muted, .label { color: #65758b; font-size: 8pt; }
            .subtitle { text-align: center; }
            .meta, .party, .items, .totals { width: 100%; border-collapse: collapse; margin-top: 12px; }
            .meta td, .party td { width: 50%; padding: 8px 10px; border: 1px solid #dfe5ec; background: #f5f7fa; }
            .party-logo { width: 48px; height: 48px; margin-bottom: 4px; }
            .party-logo img { width: 48px; height: 48px; }
            .section { font-size: 12pt; margin: 16px 0 7px; }
            .items th { background: #f0f0f0; border: 1px solid #dfdfdf; padding: 8px 4px; font-size: 8pt; }
            .items td { border: 1px solid #dfdfdf; padding: 8px 5px; text-align: center; }
            .items .description { text-align: right; }
            .totals { width: 48%; margin-right: auto; }
            .totals td { border: 1px solid #dfdfdf; padding: 7px; text-align: center; }
            .grand td { background: #f0f0f0; font-weight: bold; }
            .notes, .balance { margin-top: 12px; padding: 9px 12px; line-height: 1.8; }
            .notes { background: #f7f8fa; border-right: 3px solid #d88a4e; }
            .balance { background: #eef7f5; border-right: 3px solid #16877b; }
            .signatures { width: 100%; margin-top: 24px; text-align: center; }
            .signatures td { width: 50%; padding: 12px; }
            .foot { color: #65758b; font-size: 7.5pt; border-top: 1px solid #dfe5ec; padding-top: 8px; margin-top: 14px; text-align: center; }
            </style></head><body>
            <table width="100%" cellpadding="0" cellspacing="0"><tr><td class="top">
                <div class="title">فاکتور فروش سازمانی</div>
                <div class="subtitle">رسید ثبت در دفتر حساب</div>
            </td></tr></table>
            <table class="meta"><tr>
                <td><span class="label">شماره فاکتور</span><br><b dir="ltr">' . $number . '</b></td>
                <td><span class="label">تاریخ صدور</span><br><b>' . $this->escape(Jalali::dateTime($createdAt)) . '</b></td>
            </tr></table>
            <table class="party"><tr>
                <td>' . $this->partyHtml('خریدار / سازمان', (string)$contact['name'], (string)($contact['phone'] ?? ''), (string)($contact['address'] ?? ''), (string)($contact['logo_data'] ?? '')) . '</td>
                <td>' . $this->partyHtml('فروشنده / صادرکننده', $owner, (string)($issuerProfile['phone'] ?? ''), (string)($issuerProfile['address'] ?? ''), (string)($issuerProfile['logo_data'] ?? ''))
                    . '<br><span class="label">شماره ثبت: ' . (int)$invoice['tx_id'] . '</span></td>
            </tr></table>
            <div class="section">اقلام فاکتور</div>
            <table class="items"><thead><tr>
                <th>ردیف</th><th>شرح کالا / خدمات</th><th>تعداد</th><th>قیمت واحد (تومان)</th>
                <th>تخفیف</th><th>مبلغ تخفیف (تومان)</th><th>جمع کل (تومان)</th>
            </tr></thead><tbody>' . $itemRows . '</tbody></table>
            <table class="totals">
                <tr><td>جمع قبل از تخفیف</td><td>' . Money::format($subtotal) . ' تومان</td></tr>
                <tr><td>جمع تخفیف</td><td>' . Money::format($discountTotal) . ' تومان</td></tr>
                <tr class="grand"><td>مبلغ نهایی</td><td>' . Money::format($total) . ' تومان</td></tr>
            </table>'
            . ($invoiceNote !== ''
                ? '<div class="section">توضیحات</div><div class="notes">' . $this->escapeWithBreaks($invoiceNote) . '</div>'
                : '')
            . '<div class="balance"><b>مانده پیش از صدور:</b> ' . $this->balanceText($balanceBefore)
                . ($previousInvoiceNumber !== null
                    ? '<br><b>شماره فاکتور قبلی:</b> <span dir="ltr">' . $this->escape($previousInvoiceNumber) . '</span>'
                    : '')
                . '<br><b>مانده پس از صدور:</b> ' . $this->balanceText((int)$invoice['balance']) . '</div>
            <div class="section">اعضای دریافت‌کننده</div>
            <div class="notes">' . $this->escape($owner) . ' · مالک حساب<br>' . $memberText . '</div>
            <table class="signatures"><tr><td>امضای فروشنده<br><br>____________________</td>
                <td>امضای خریدار<br><br>____________________</td></tr></table>
            <div class="foot">این فایل رسید داخلی دفتر حساب است و جایگزین فاکتور رسمی مالیاتی یا رسید بانکی نیست.</div>
            </body></html>';

        $options = PdfFonts::options($this->btitrFontPath);
        $options['format'] = 'A4';
        $pdf = new Mpdf($options);
        $pdf->SetDirectionality('rtl');
        $pdf->SetTitle('فاکتور ' . $invoice['invoice_no']);
        $pdf->SetFooter('صفحه {PAGENO} از {nbpg}');
        $pdf->WriteHTML($html);
        $pdf->Output($path, Destination::FILE);
    }

    private function previousInvoiceNumber(int $contactId, int $beforeTxId): ?string
    {
        $previousId = $this->transactions->previousIdForContact($contactId, $beforeTxId);
        if ($previousId === null) {
            return null;
        }

        $invoiceNo = $this->db->val('SELECT invoice_no FROM organization_invoices WHERE tx_id = ?', [$previousId]);
        return is_string($invoiceNo) && $invoiceNo !== ''
            ? $invoiceNo
            : 'ORG-' . str_pad((string)$previousId, 8, '0', STR_PAD_LEFT);
    }

    /** @return array{0:string,1:array<string,mixed>} */
    private function issuerDetails(int $userId): array
    {
        $user = $this->users->find($userId);
        $profile = $this->issuerProfiles->find($userId) ?? [];
        $issuerName = trim((string)($profile['company_name'] ?? '')) ?: UserRepo::displayName($user);
        $profile['phone'] = trim((string)($profile['phone'] ?? '')) ?: ($user['profile_phone'] ?? '');
        $profile['address'] = trim((string)($profile['address'] ?? '')) ?: ($user['profile_address'] ?? '');
        return [$issuerName, $profile];
    }

    private function partyHtml(string $title, string $name, string $phone, string $address, string $logoData): string
    {
        $html = '<b>' . $this->escape($title) . '</b><br>';
        if ($logoData !== '') {
            $html .= '<div class="party-logo"><img src="' . $this->escape($logoData) . '" /></div>';
        }
        $html .= '<b>' . $this->escape($name) . '</b>';
        if ($phone !== '') {
            $html .= '<br><span class="label">تلفن: ' . $this->escape($phone) . '</span>';
        }
        if ($address !== '') {
            $html .= '<br><span class="label">نشانی: ' . $this->escape($address) . '</span>';
        }
        return $html;
    }

    /** @param array<string,mixed> $transaction @param list<string> $memberNames @param array<string,mixed> $contact @param array<string,mixed> $issuerProfile */
    private function render(
        string $path,
        array $transaction,
        string $organization,
        string $owner,
        array $memberNames,
        string $defaultInvoiceNote,
        ?string $previousInvoiceNumber,
        array $contact,
        array $issuerProfile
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
            .party-logo { width: 48px; height: 48px; margin-bottom: 4px; }
            .party-logo img { width: 48px; height: 48px; }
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
                <td>' . $this->partyHtml('خریدار / سازمان', $organization, (string)($contact['phone'] ?? ''), (string)($contact['address'] ?? ''), (string)($contact['logo_data'] ?? ''))
                    . '<br><span class="label">تعداد اعضا: ' . count($memberNames) . '</span></td>
                <td>' . $this->partyHtml('فروشنده / صادرکننده', $owner, (string)($issuerProfile['phone'] ?? ''), (string)($issuerProfile['address'] ?? ''), (string)($issuerProfile['logo_data'] ?? ''))
                    . '<br><span class="label">حساب صادرکننده</span></td>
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

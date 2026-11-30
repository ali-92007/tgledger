<?php
declare(strict_types=1);

namespace App\Export;

use App\Support\Money;
use App\Support\Jalali;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

final class PdfExporter implements ExporterInterface
{
    public function __construct(
        private string $accountName,
        private string $period,
        private ?string $btitrFontPath = null
    ) {
    }

    public function extension(): string
    {
        return 'pdf';
    }

    public function write(string $dir, string $basename, string $sheetName, array $headers, array $rows): string
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create PDF export directory.');
        }
        if (!is_writable($dir)) {
            throw new \RuntimeException('PDF export directory is not writable.');
        }

        $columns = [0, 1, 3, 4, 5, 6, 7, 8];
        $headerHtml = '';
        foreach ($columns as $column) {
            $headerHtml .= '<th>' . $this->escape($headers[$column] ?? '') . '</th>';
        }

        $increase = $decrease = 0;
        $tableRows = '';
        foreach ($rows as $row) {
            $voided = ($row[8] ?? '') === 'لغوشده';
            if (!$voided && ($row[3] ?? '') === 'افزایش بدهی') {
                $increase += (int)$row[4];
            } elseif (!$voided && ($row[3] ?? '') === 'کاهش بدهی') {
                $decrease += (int)$row[4];
            }
            $values = [
                (string)($row[0] ?? ''),
                (string)($row[1] ?? ''),
                (string)($row[3] ?? ''),
                Money::format((int)($row[4] ?? 0)),
                (string)($row[5] ?? ''),
                $this->signedMoney((int)($row[6] ?? 0)),
                (string)($row[7] ?? ''),
                (string)($row[8] ?? ''),
            ];
            $tableRows .= '<tr class="' . ($voided ? 'voided' : '') . '">';
            foreach ($values as $value) {
                $tableRows .= '<td>' . ($value === '' ? '—' : $this->escape($value)) . '</td>';
            }
            $tableRows .= '</tr>';
        }

        $endBalance = (int)($rows[array_key_last($rows)][6] ?? 0);
        $html = '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><style>
            body, td, th, .label, .value { font-family: vazirmatn; color: #263445; font-size: 9pt; }
            .top { border-bottom: 4px solid #d88a4e; padding: 8px 0 12px; }
            .title { font-family: btitr; color: #17345c; font-size: 19pt; }
            .sub { color: #65758b; font-size: 8pt; margin-top: 3px; }
            .meta { width: 100%; margin-top: 12px; border-collapse: collapse; }
            .meta td { width: 50%; padding: 8px 10px; background: #f5f7fa; border: 1px solid #dfe5ec; }
            .label { color: #65758b; font-size: 8pt; }
            .summary { width: 100%; margin: 12px 0; border-collapse: separate; border-spacing: 5px; }
            .summary td { width: 33.3%; background: #f5f7fa; border: 1px solid #dfe5ec; padding: 8px; text-align: center; }
            .value { color: #17345c; font-size: 11pt; font-weight: bold; }
            .section { font-family: btitr; color: #17345c; font-size: 12pt; margin: 12px 0 6px; }
            table.items { width: 100%; border-collapse: collapse; }
            .items th { font-family: vazirmatn; background: #f0f0f0; color: #263d5b; font-size: 8pt; padding: 7px 4px; border: 1px solid #dfdfdf; }
            .items td { font-family: vazirmatn; padding: 6px 4px; border: 1px solid #e2e6eb; font-size: 8pt; vertical-align: top; }
            .items .reason { width: 22%; }
            .voided { color: #8a929d; background: #f7f7f7; }
            .foot { color: #65758b; font-size: 8pt; border-top: 1px solid #dfe5ec; padding-top: 7px; margin-top: 12px; }
            </style></head><body>
            <table width="100%" cellpadding="0" cellspacing="0"><tr><td class="top">
                <div class="title">' . $this->escape($sheetName) . '</div>
                <div class="sub">گزارش دفتر حساب</div>
            </td></tr></table>
            <table class="meta" cellpadding="0" cellspacing="0"><tr>
                <td><span class="label">سازمان / حساب</span><br><b>' . $this->escape($this->accountName) . '</b></td>
                <td><span class="label">دوره گزارش</span><br><b>' . $this->escape($this->period) . '</b></td>
            </tr></table>
            <table class="summary" cellpadding="0" cellspacing="0"><tr>
                <td><div class="label">جمع افزایش</div><div class="value">' . Money::format($increase) . ' تومان</div></td>
                <td><div class="label">جمع کاهش</div><div class="value">' . Money::format($decrease) . ' تومان</div></td>
                <td><div class="label">مانده پایان دوره</div><div class="value">' . $this->signedMoney($endBalance) . ' تومان</div></td>
            </tr></table>
            <div class="section">ریز تراکنش‌ها</div>
            <table class="items" cellpadding="0" cellspacing="0"><thead><tr>' . $headerHtml . '</tr></thead><tbody>'
            . $tableRows . '</tbody></table>
            <div class="foot">تاریخ تهیه: ' . $this->escape(Jalali::dateTime(time())) . ' · تعداد ردیف‌ها: ' . count($rows) . '</div>
            </body></html>';

        $options = PdfFonts::options($this->btitrFontPath);
        $options['format'] = 'A4-L';
        $pdf = new Mpdf($options);
        $pdf->SetDirectionality('rtl');
        $pdf->SetTitle('صورت‌حساب ' . $this->accountName . ' - ' . $this->period);
        $pdf->SetFooter('صفحه {PAGENO} از {nbpg}');
        $pdf->WriteHTML($html);
        $path = rtrim($dir, '/') . '/' . $basename . '.pdf';
        $pdf->Output($path, Destination::FILE);
        return $path;
    }

    private function signedMoney(int $amount): string
    {
        if ($amount === 0) {
            return '۰';
        }
        return ($amount > 0 ? '+' : '−') . Money::format($amount);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

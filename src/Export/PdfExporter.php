<?php
declare(strict_types=1);

namespace App\Export;

use App\Support\Money;
use App\Support\Jalali;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

final class PdfExporter implements ExporterInterface
{
    public function __construct(private string $accountName, private string $period)
    {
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
        $title = $this->escape($sheetName);
        $html = '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><style>
            body { font-family: dejavusans; color: #172b4d; font-size: 9pt; }
            .top { background-color: #17345c; color: #ffffff; padding: 14px 18px; }
            .title { font-size: 17pt; font-weight: bold; }
            .sub { font-size: 9pt; color: #e2eaf5; }
            .summary { width: 100%; margin: 14px 0; }
            .summary td { width: 33.3%; background-color: #f3f6f9; padding: 10px; text-align: center; }
            .label { color: #65758b; font-size: 8pt; }
            .value { font-size: 11pt; font-weight: bold; }
            table.items { width: 100%; border-collapse: collapse; }
            .items th { background-color: #eaf0f6; color: #263d5b; font-size: 8pt; padding: 7px 4px; border-bottom: 1px solid #ccd6e2; }
            .items td { padding: 6px 4px; border-bottom: 1px solid #e6ebf0; font-size: 8pt; }
            .items .reason { width: 23%; }
            .voided { color: #8a929d; background-color: #f7f7f7; }
            .foot { color: #65758b; font-size: 8pt; margin-top: 16px; }
            </style></head><body>
            <table width="100%" cellpadding="0" cellspacing="0"><tr><td class="top">
                <div class="title">صورت‌حساب ' . $title . '</div>
                <div class="sub">' . $this->escape($this->accountName) . ' · دوره: ' . $this->escape($this->period) . '</div>
            </td></tr></table>
            <table class="summary" cellpadding="0" cellspacing="6"><tr>
                <td><div class="label">جمع افزایش</div><div class="value">' . Money::format($increase) . ' تومان</div></td>
                <td><div class="label">جمع کاهش</div><div class="value">' . Money::format($decrease) . ' تومان</div></td>
                <td><div class="label">مانده پایان دوره</div><div class="value">' . $this->signedMoney($endBalance) . ' تومان</div></td>
            </tr></table>
            <table class="items" cellpadding="0" cellspacing="0"><thead><tr>' . $headerHtml . '</tr></thead><tbody>'
            . $tableRows . '</tbody></table>
            <div class="foot">گزارش تولیدشده در ' . $this->escape(Jalali::dateTime(time())) . ' · ' . count($rows) . ' ردیف</div>
            </body></html>';

        $pdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'default_font' => 'dejavusans',
            'tempDir' => sys_get_temp_dir(),
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);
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

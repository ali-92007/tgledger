<?php
declare(strict_types=1);

namespace App\Service;

use App\Export\CsvExporter;
use App\Export\ExporterInterface;
use App\Export\PdfExporter;
use App\Export\XlsxExporter;
use App\Repo\ContactRepo;
use App\Repo\TransactionRepo;
use App\Support\Fa;
use App\Support\Jalali;
use App\Support\UserError;

/** Builds the ledger table and hands it to an exporter (xlswriter → .xlsx, else .csv). */
final class ExportService
{
    private ExporterInterface $exporter;

    public function __construct(
        private TransactionRepo $tx,
        private ContactRepo $contacts,
        private string $dir,
        private ?\App\Repo\SettlementRepo $settlements = null,
        ?ExporterInterface $exporter = null,
        private ?string $btitrFontPath = null
    ) {
        $this->exporter = $exporter ?? (XlsxExporter::available() ? new XlsxExporter() : new CsvExporter());
    }

    /**
     * @param int|string|null $scope null = only the open period (default) · 'all' = everything · int = one settlement
     * @return array{path:string, filename:string, rows:int}
     */
    public function ledger(int $userId, ?int $contactId = null, int|string|null $scope = null, string $format = 'excel'): array
    {
        if (!in_array($format, ['excel', 'pdf'], true)) {
            throw new UserError('فرمت خروجی نامعتبر است.');
        }
        $periodTitle = null;
        if (is_int($scope)) {
            $st = $this->settlements?->find($userId, $scope) ?? throw new UserError('این تسویه پیدا نشد.');
            if ($contactId !== null && (int)$st['contact_id'] !== $contactId) {
                throw new UserError('این تسویه مربوط به شخص دیگری است.');
            }
            $contactId = (int)$st['contact_id'];
            $periodTitle = (string)$st['title'];
        }
        $name = 'همه';
        if ($contactId !== null) {
            $c = $this->contacts->find($userId, $contactId) ?? throw new UserError('شخص پیدا نشد.');
            $name = (string)$c['name'];
        }
        $data = $this->tx->allForExport($userId, $contactId, $scope);
        if ($data === []) {
            throw new UserError($scope === null && $this->settlements?->countForUser($userId) > 0
                ? 'از آخرین تسویه تراکنش جدیدی ثبت نشده؛ برای گزارش قبلی‌ها یک تسویه را انتخاب کن.'
                : 'هنوز تراکنشی برای خروجی گرفتن نیست.');
        }

        $titles = [];
        if (is_int($scope) && $periodTitle !== null) {
            $titles[$scope] = $periodTitle;
        }
        if ($scope === 'all' && $this->settlements !== null && $contactId !== null) {
            foreach ($this->settlements->forContact($userId, $contactId, 1000) as $st) {
                $titles[(int)$st['id']] = (string)$st['title'];
            }
        }
        $running = [];
        $rows = [];
        foreach ($data as $i => $r) {
            $cid = (int)$r['contact_id'];
            $voided = $r['voided_at'] !== null;
            $running[$cid] = ($running[$cid] ?? 0) + ($voided ? 0 : (int)$r['delta']);
            $rows[] = [
                $i + 1,
                Jalali::dateTime((int)$r['created_at']),
                (string)$r['contact_name'],
                (int)$r['delta'] > 0 ? 'افزایش بدهی' : 'کاهش بدهی',
                abs((int)$r['delta']),
                (string)($r['reason'] ?? ''),
                $running[$cid],
                match ($r['source']) { 'claim' => 'اعلام دوست (تاییدشده)', 'plan' => 'اقساط', default => 'دستی' },
                $voided ? 'لغوشده' : 'فعال',
                $r['settlement_id'] === null ? 'جاری' : ($titles[(int)$r['settlement_id']] ?? 'تسویه‌شده'),
            ];
        }

        @mkdir($this->dir, 0775, true);
        $tag = $periodTitle !== null ? '_' . $periodTitle : ($scope === 'all' ? '_کامل' : '');
        $base = 'ledger_' . preg_replace('/[^\p{L}\p{N}_-]+/u', '_', Fa::norm($name . $tag)) . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(2));
        $period = $periodTitle ?? ($scope === 'all' ? 'همه‌ی دوره‌ها' : 'جاری');
        $exporter = $format === 'pdf'
            ? new PdfExporter($name, $period, $this->btitrFontPath)
            : $this->exporter;
        $path = $exporter->write($this->dir, $base, $format === 'pdf' ? 'صورت‌حساب' : 'حساب', [
            'ردیف', 'تاریخ', 'شخص', 'نوع', 'مبلغ (تومان)', 'علت', 'مانده شخص (+ طلب / - بدهی)', 'منبع', 'وضعیت', 'دوره',
        ], $rows);

        return ['path' => $path, 'filename' => basename($path), 'rows' => count($rows)];
    }
}

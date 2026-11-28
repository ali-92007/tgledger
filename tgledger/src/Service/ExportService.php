<?php
declare(strict_types=1);

namespace App\Service;

use App\Export\CsvExporter;
use App\Export\ExporterInterface;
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
        ?ExporterInterface $exporter = null
    ) {
        $this->exporter = $exporter ?? (XlsxExporter::available() ? new XlsxExporter() : new CsvExporter());
    }

    /** @return array{path:string, filename:string, rows:int} */
    public function ledger(int $userId, ?int $contactId = null): array
    {
        $name = 'همه';
        if ($contactId !== null) {
            $c = $this->contacts->find($userId, $contactId) ?? throw new UserError('شخص پیدا نشد.');
            $name = (string)$c['name'];
        }
        $data = $this->tx->allForExport($userId, $contactId);
        if ($data === []) {
            throw new UserError('هنوز تراکنشی برای خروجی گرفتن نیست.');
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
                $r['source'] === 'claim' ? 'اعلام دوست (تاییدشده)' : 'دستی',
                $voided ? 'لغوشده' : 'فعال',
            ];
        }

        @mkdir($this->dir, 0775, true);
        $base = 'ledger_' . preg_replace('/[^\p{L}\p{N}_-]+/u', '_', Fa::norm($name)) . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(2));
        $path = $this->exporter->write($this->dir, $base, 'حساب', [
            'ردیف', 'تاریخ', 'شخص', 'نوع', 'مبلغ (تومان)', 'علت', 'مانده شخص (+ طلب / - بدهی)', 'منبع', 'وضعیت',
        ], $rows);

        return ['path' => $path, 'filename' => basename($path), 'rows' => count($rows)];
    }
}

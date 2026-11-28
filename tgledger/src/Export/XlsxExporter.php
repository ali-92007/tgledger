<?php
declare(strict_types=1);

namespace App\Export;

/** Real .xlsx through the PECL xlswriter extension (\Vtiful\Kernel\Excel). */
final class XlsxExporter implements ExporterInterface
{
    public static function available(): bool
    {
        return extension_loaded('xlswriter') && class_exists(\Vtiful\Kernel\Excel::class);
    }

    public function extension(): string
    {
        return 'xlsx';
    }

    public function write(string $dir, string $basename, string $sheetName, array $headers, array $rows): string
    {
        $excel = new \Vtiful\Kernel\Excel(['path' => $dir]);
        return $excel
            ->fileName($basename . '.xlsx', $sheetName)
            ->header($headers)
            ->data($rows)
            ->output();
    }
}

<?php
declare(strict_types=1);

namespace App\Export;

/** Fallback when xlswriter is not installed: UTF-8 (with BOM) CSV that Excel opens fine. */
final class CsvExporter implements ExporterInterface
{
    public function extension(): string
    {
        return 'csv';
    }

    public function write(string $dir, string $basename, string $sheetName, array $headers, array $rows): string
    {
        $path = rtrim($dir, '/') . '/' . $basename . '.csv';
        $fh = fopen($path, 'wb') ?: throw new \RuntimeException('cannot write export');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, $headers, ',', '"', '\\');
        foreach ($rows as $row) {
            fputcsv($fh, $row, ',', '"', '\\');
        }
        fclose($fh);
        return $path;
    }
}

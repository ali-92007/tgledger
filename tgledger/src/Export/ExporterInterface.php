<?php
declare(strict_types=1);

namespace App\Export;

interface ExporterInterface
{
    public function extension(): string;

    /**
     * Write a table to $dir and return the absolute file path.
     * @param list<string> $headers
     * @param list<list<string|int|float|null>> $rows
     */
    public function write(string $dir, string $basename, string $sheetName, array $headers, array $rows): string;
}

<?php
declare(strict_types=1);

namespace App\Export;

use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;

final class PdfFonts
{
    /** @return array<string,mixed> */
    public static function options(?string $btitrPath = null): array
    {
        $fontDir = dirname(__DIR__, 2) . '/assets/fonts';
        foreach (['Vazirmatn-Regular.ttf', 'Vazirmatn-Bold.ttf'] as $file) {
            if (!is_file($fontDir . '/' . $file)) {
                throw new \RuntimeException('Required Vazirmatn font file is missing: ' . $file);
            }
        }

        $fontDirs = (new ConfigVariables())->getDefaults()['fontDir'];
        $fontData = (new FontVariables())->getDefaults()['fontdata'];
        $fontDirs[] = $fontDir;
        $fontData['vazirmatn'] = [
            'R' => 'Vazirmatn-Regular.ttf',
            'B' => 'Vazirmatn-Bold.ttf',
            'useOTL' => 0xFF,
            'useKashida' => 75,
        ];

        if ($btitrPath !== null && $btitrPath !== '') {
            if (!is_file($btitrPath)) {
                throw new \RuntimeException('Configured B Titr font file does not exist.');
            }
            $fontDir = dirname($btitrPath);
            if (!in_array($fontDir, $fontDirs, true)) {
                $fontDirs[] = $fontDir;
            }
            $fontData['btitr'] = [
                'R' => basename($btitrPath),
                'B' => basename($btitrPath),
            ];
        } else {
            $fontData['btitr'] = [
                'R' => 'Vazirmatn-Bold.ttf',
                'B' => 'Vazirmatn-Bold.ttf',
                'useOTL' => 0xFF,
                'useKashida' => 75,
            ];
        }

        $cacheKey = $btitrPath === null || $btitrPath === ''
            ? 'vazirmatn-default'
            : hash('sha256', $btitrPath);
        $tempDir = sys_get_temp_dir() . '/tgledger-mpdf-' . substr($cacheKey, 0, 12);
        if (!is_dir($tempDir) && !mkdir($tempDir, 0775, true) && !is_dir($tempDir)) {
            throw new \RuntimeException('Could not create PDF font cache directory.');
        }

        return [
            'mode' => 'utf-8',
            'default_font' => 'vazirmatn',
            'fontDir' => $fontDirs,
            'fontdata' => $fontData,
            'tempDir' => $tempDir,
            'autoScriptToLang' => true,
            'autoLangToFont' => false,
        ];
    }
}

<?php
declare(strict_types=1);

namespace App\Support;

final class OrganizationLogo
{
    private const MAX_BYTES = 524288;

    public static function normalize(?string $data): ?string
    {
        $data = trim((string)$data);
        if ($data === '') {
            return null;
        }
        if (strlen($data) > 720000
            || preg_match('#\Adata:image/(png|jpeg);base64,([A-Za-z0-9+/]+={0,2})\z#D', $data, $match) !== 1) {
            throw new UserError('لوگو باید تصویر PNG یا JPEG معتبر و حداکثر ۵۱۲ کیلوبایت باشد.');
        }

        $binary = base64_decode($match[2], true);
        if (!is_string($binary) || strlen($binary) > self::MAX_BYTES) {
            throw new UserError('حجم لوگو نباید بیشتر از ۵۱۲ کیلوبایت باشد.');
        }
        $image = @getimagesizefromstring($binary);
        $mime = 'image/' . $match[1];
        if (!is_array($image)
            || !in_array($image['mime'] ?? '', ['image/png', 'image/jpeg'], true)
            || ($image['mime'] ?? '') !== $mime
            || ($image[0] ?? 0) < 1
            || ($image[1] ?? 0) < 1
            || ($image[0] ?? 0) > 2000
            || ($image[1] ?? 0) > 2000
            || ($image[0] * $image[1]) > 4000000) {
            throw new UserError('فایل لوگو تصویر PNG یا JPEG معتبر نیست یا ابعاد آن بیش از حد مجاز است.');
        }

        return 'data:' . $mime . ';base64,' . base64_encode($binary);
    }
}

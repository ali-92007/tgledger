<?php
declare(strict_types=1);

namespace App\Repo;

use App\Core\Database;
use App\Support\OrganizationLogo;
use App\Support\Text;
use App\Support\UserError;

final class IssuerProfileRepo
{
    public function __construct(private Database $db)
    {
    }

    /** @return array<string,mixed>|null */
    public function find(int $userId): ?array
    {
        return $this->db->one('SELECT * FROM issuer_profiles WHERE user_id = ?', [$userId]);
    }

    /** @return array<string,mixed> */
    public function save(int $userId, string $companyName, string $phone, string $address, ?string $logoData): array
    {
        $companyName = Text::squash($companyName);
        $phone = Text::squash($phone);
        $address = trim(str_replace(["\r\n", "\r"], "\n", $address));
        $logoData = OrganizationLogo::normalize($logoData);

        if ($companyName === '' || mb_strlen($companyName) > 100) {
            throw new UserError('نام صادرکننده باید بین ۱ تا ۱۰۰ نویسه باشد.');
        }
        if (mb_strlen($phone) > 50) {
            throw new UserError('شماره تماس حداکثر ۵۰ نویسه باشد.');
        }
        if (mb_strlen($address) > 1000) {
            throw new UserError('نشانی حداکثر ۱۰۰۰ نویسه باشد.');
        }

        $this->db->run(
            'INSERT INTO issuer_profiles (user_id, company_name, phone, address, logo_data, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT(user_id) DO UPDATE SET
                 company_name = excluded.company_name,
                 phone = excluded.phone,
                 address = excluded.address,
                 logo_data = excluded.logo_data,
                 updated_at = excluded.updated_at',
            [$userId, $companyName, $phone === '' ? null : $phone, $address === '' ? null : $address, $logoData, time()]
        );
        return $this->find($userId) ?? throw new \LogicException('issuer profile insert');
    }
}

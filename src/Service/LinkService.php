<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\Database;
use App\Repo\ContactRepo;
use App\Repo\InviteRepo;
use App\Repo\UserRepo;
use App\Support\UserError;

/** Connects a contact to the friend's own Telegram account (read-only view + payment claims). */
final class LinkService
{
    public function __construct(
        private Database $db,
        private InviteRepo $invites,
        private ContactRepo $contacts,
        private UserRepo $users
    ) {
    }

    public function createInvite(int $ownerId, int $contactId): string
    {
        $c = $this->contacts->find($ownerId, $contactId) ?? throw new UserError('شخص پیدا نشد.');
        if ($c['contact_type'] !== 'organization' && $c['linked_user_id'] !== null) {
            throw new UserError('این شخص قبلاً وصل شده است.');
        }
        return $this->invites->create($ownerId, $contactId, $c['contact_type'] === 'organization');
    }

    /** @return array<string,mixed> */
    public function peek(string $token): array
    {
        $inv = $this->invites->live($token);
        if ($inv === null || $inv['archived_at'] !== null) {
            throw new UserError('لینک دعوت نامعتبر یا منقضی شده است.');
        }
        return $inv;
    }

    /** @return array<string,mixed> invite row (owner + contact info) */
    public function accept(int $friendId, string $token): array
    {
        return $this->db->transaction(function () use ($friendId, $token): array {
            $inv = $this->peek($token);
            if ((int)$inv['owner_id'] === $friendId) {
                throw new UserError('این لینک را برای دوستت بفرست، نه خودت 🙂');
            }
            if ($inv['contact_type'] === 'organization') {
                if ($this->contacts->hasOrganizationMember((int)$inv['contact_id'], $friendId)) {
                    throw new UserError('تو قبلاً عضو این سازمان شده‌ای.');
                }
                if (!$this->invites->markUsed($token, $friendId)) {
                    throw new UserError('این لینک دعوت قبلاً استفاده شده است.');
                }
                if (!$this->contacts->addOrganizationMember((int)$inv['contact_id'], $friendId)) {
                    throw new UserError('تو قبلاً عضو این سازمان شده‌ای.');
                }
            } else {
                if ($inv['linked_user_id'] !== null) {
                    throw new UserError('این حساب قبلاً به کسی وصل شده است.');
                }
                if (!$this->invites->markUsed($token, $friendId)) {
                    throw new UserError('این لینک دعوت قبلاً استفاده شده است.');
                }
                $this->contacts->link((int)$inv['contact_id'], $friendId);
            }
            $this->users->markInvited($friendId);
            return $inv;
        });
    }

    public function decline(string $token): void
    {
        $this->invites->revoke($token);
    }
}

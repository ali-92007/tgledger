<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\Database;
use App\Core\EventBus;
use App\Repo\ClaimRepo;
use App\Repo\ContactRepo;
use App\Support\Text;
use App\Support\UserError;

/**
 * A linked friend can only *claim* "I paid X". Nothing touches the owner's ledger until the owner approves.
 */
final class ClaimService
{
    private const MAX_PENDING_PER_CONTACT = 10;

    public function __construct(
        private Database $db,
        private ClaimRepo $claims,
        private ContactRepo $contacts,
        private LedgerService $ledger,
        private EventBus $events
    ) {
    }

    /** @return array<string,mixed> the created claim */
    public function create(int $friendId, int $contactId, int $amount, ?string $reason): array
    {
        $shared = $this->contacts->findShared($friendId, $contactId) ?? throw new UserError('این حساب برای تو فعال نیست.');
        if ($amount <= 0 || $amount > LedgerService::MAX_AMOUNT) {
            throw new UserError('مبلغ نامعتبر است.');
        }
        if ($this->claims->pendingForContact($friendId, $contactId) >= self::MAX_PENDING_PER_CONTACT) {
            throw new UserError('چند درخواست بی‌پاسخ داری؛ صبر کن تایید شوند.');
        }
        $reason = $reason === null ? null : Text::clip(Text::squash($reason), 300);
        $id = $this->claims->create([
            'claimant_id' => $friendId, 'owner_id' => (int)$shared['owner_id'], 'contact_id' => $contactId,
            'type' => 'sub', 'amount' => $amount, 'reason' => $reason === '' ? null : $reason,
        ]);
        $claim = $this->claims->find($id) ?? throw new \LogicException('claim');
        $this->events->emit('claim.created', ['claim_id' => $id]);
        return $claim;
    }

    /**
     * @return array{claim:array<string,mixed>, tx:array<string,mixed>}
     */
    public function approve(int $ownerId, int $claimId): array
    {
        $out = $this->db->transaction(function () use ($ownerId, $claimId): array {
            $claim = $this->claims->find($claimId);
            if ($claim === null || (int)$claim['owner_id'] !== $ownerId) {
                throw new UserError('درخواست پیدا نشد.');
            }
            if ($claim['status'] !== 'pending') {
                throw new UserError('این درخواست قبلاً بررسی شده.');
            }
            $tx = $this->ledger->record(
                $ownerId, (int)$claim['contact_id'], (string)$claim['type'], (int)$claim['amount'],
                $claim['reason'], 'claim', $claimId, (int)$claim['claimant_id']
            );
            if (!$this->claims->resolve($claimId, 'approved', $tx['id'])) {
                throw new UserError('این درخواست قبلاً بررسی شده.');
            }
            return ['claim' => $claim, 'tx' => $tx];
        });
        $this->events->emit('claim.approved', ['claim_id' => $claimId, 'balance' => $out['tx']['balance']]);
        return $out;
    }

    /** @return array<string,mixed> the rejected claim */
    public function reject(int $ownerId, int $claimId): array
    {
        $claim = $this->claims->find($claimId);
        if ($claim === null || (int)$claim['owner_id'] !== $ownerId) {
            throw new UserError('درخواست پیدا نشد.');
        }
        if (!$this->claims->resolve($claimId, 'rejected')) {
            throw new UserError('این درخواست قبلاً بررسی شده.');
        }
        $this->events->emit('claim.rejected', ['claim_id' => $claimId]);
        return $claim;
    }
}

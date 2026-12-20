<?php
declare(strict_types=1);

namespace App\Modules\Installments;

use App\Api\ApiContext;
use App\Api\ApiRouter;
use App\Core\Container;
use App\Repo\PlanRepo;
use App\Repo\UserRepo;
use App\Service\PlanService;
use App\Support\Jalali;
use App\Support\Money;
use App\Support\PlanView;
use App\Support\UserError;

/** Mini-app endpoints for installment plans. Same service the bot uses. */
final class InstallmentsApi
{
    public function __construct(private Container $di)
    {
    }

    public function register(ApiRouter $r): void
    {
        $r->get('/plans', [$this, 'plans']);
        $r->post('/plans', [$this, 'create']);
        $r->get('/plans/{id}', [$this, 'detail']);
        $r->post('/plans/{id}/update', [$this, 'update']);
        $r->post('/plans/{id}/cancel', [$this, 'cancel']);
        $r->get('/upcoming', [$this, 'upcoming']);

        $r->post('/installments/{id}/paid', [$this, 'paid']);
        $r->post('/installments/{id}/undo', [$this, 'undo']);
        $r->post('/installments/{id}/reject', [$this, 'reject']);
        $r->post('/installments/{id}/claim', [$this, 'claim']);

        $r->get('/shared-plans', [$this, 'sharedPlans']);
        $r->get('/shared-plans/{id}', [$this, 'sharedDetail']);
    }

    private function svc(): PlanService { return $this->di->get(PlanService::class); }
    private function repo(): PlanRepo { return $this->di->get(PlanRepo::class); }

    // ---- serializers -------------------------------------------------------------------------

    /** @param array<string,mixed> $p */
    private function plan(array $p, bool $asFriend = false): array
    {
        $total = (int)$p['total'];
        $paid = (int)($p['paid_sum'] ?? 0);
        $out = [
            'id' => (int)$p['id'],
            'kind' => (string)$p['kind'],
            'kind_label' => PlanView::kind((string)$p['kind']),
            'direction' => (string)$p['direction'],
            'account_scope' => (string)($p['account_scope'] ?? 'personal'),
            // what this viewer does with the money: receive or pay
            'side' => $asFriend
                ? ($p['direction'] === 'lent' ? 'pay' : 'receive')
                : ($p['direction'] === 'lent' ? 'receive' : 'pay'),
            'role' => $asFriend ? 'friend' : 'owner',
            'title' => (string)$p['title'],
            'contact_id' => $p['contact_id'] !== null ? (int)$p['contact_id'] : null,
            'contact_name' => $p['contact_name'] !== null ? (string)$p['contact_name'] : null,
            'total' => $total,
            'paid' => $paid,
            'remaining' => $total - $paid,
            'n_parts' => (int)$p['n_parts'],
            'paid_n' => (int)($p['paid_n'] ?? 0),
            'remaining_n' => (int)($p['remaining_n'] ?? max(0, (int)$p['n_parts'] - (int)($p['paid_n'] ?? 0))),
            'next_installment_amount' => (int)($p['next_installment_amount'] ?? 0),
            'next_part_id' => $p['next_part_id'] !== null ? (int)$p['next_part_id'] : null,
            'remaining_sum' => (int)($p['remaining_sum'] ?? ($total - $paid)),
            'closed' => $p['closed_at'] !== null,
            'shared' => (bool)$p['shared'],
            'in_ledger' => (bool)$p['in_ledger'],
            'linked' => $p['linked_user_id'] !== null || (int)($p['member_count'] ?? 0) > 0,
            'remind_before' => (int)$p['remind_before'],
            'ref_no' => $p['ref_no'] !== null ? (string)$p['ref_no'] : null,
            'note' => $p['note'] !== null ? (string)$p['note'] : null,
            'first_due' => !empty($p['first_due']) ? Jalali::shortIso((string)$p['first_due']) : '',
            'next_due' => null,
        ];
        if (!empty($p['next_due'])) {
            $out['next_due'] = ['iso' => (string)$p['next_due'], 'label' => Jalali::longIso((string)$p['next_due']), 'days' => PlanView::daysUntil((string)$p['next_due'])];
        }
        if ($asFriend) {
            $out['owner'] = UserRepo::displayName($this->di->get(UserRepo::class)->find((int)$p['user_id']));
        }
        return $out;
    }

    /** @param array<string,mixed> $i */
    private function part(array $i, array $plan, bool $asFriend): array
    {
        $unpaid = $i['status'] !== 'paid';
        $lent = $plan['direction'] === 'lent';
        return [
            'id' => (int)$i['id'],
            'seq' => (int)$i['seq'],
            'due' => (string)$i['due_date'],
            'label' => Jalali::longIso((string)$i['due_date']),
            'short' => Jalali::shortIso((string)$i['due_date']),
            'days' => PlanView::daysUntil((string)$i['due_date']),
            'amount' => (int)$i['amount'],
            'status' => (string)$i['status'],
            'paid_day' => $i['paid_at'] !== null ? Jalali::long((int)$i['paid_at']) : null,
            // owner marks paid / approves; the linked friend can only announce "I paid" (lent plans)
            'can_pay' => !$asFriend && $unpaid,
            'can_reject' => !$asFriend && $i['status'] === 'claimed',
            'can_claim' => $asFriend && $lent && $i['status'] === 'pending',
            'can_undo' => !$asFriend && $i['status'] === 'paid',
        ];
    }

    /** @param array<string,mixed> $d plan + parts */
    private function full(array $d, bool $asFriend): array
    {
        return ['plan' => $this->plan($d, $asFriend) + ['parts' => array_map(fn($i) => $this->part($i, $d, $asFriend), $d['parts'])]];
    }

    private function money(ApiContext $c, string $key): int
    {
        if (is_numeric($c->body[$key] ?? null)) {
            return (int)$c->body[$key];
        }
        $text = $c->str($key . '_text');
        return $text !== '' ? (Money::parse($text) ?? throw new UserError('مبلغ نامعتبر است.')) : 0;
    }

    // ---- handlers ----------------------------------------------------------------------------

    public function plans(ApiContext $c): array
    {
        $rows = $this->svc()->listFor($c->userId());
        $scope = $c->str('scope');
        if (in_array($scope, ['personal', 'family'], true)) {
            $rows = array_values(array_filter($rows, static fn($p) => (string)($p['account_scope'] ?? 'personal') === $scope));
        }
        $recv = $pay = 0;
        $summary = [
            'receive' => ['remaining' => 0, 'paid' => 0, 'total' => 0, 'remaining_n' => 0, 'paid_n' => 0, 'active_count' => 0, 'next_installment_amount' => 0],
            'pay' => ['remaining' => 0, 'paid' => 0, 'total' => 0, 'remaining_n' => 0, 'paid_n' => 0, 'active_count' => 0, 'next_installment_amount' => 0],
        ];
        foreach ($rows as $p) {
            $section = $p['direction'] === 'lent' ? 'receive' : 'pay';
            $rem = (int)$p['total'] - (int)$p['paid_sum'];
            if ($p['closed_at'] === null) {
                $p['direction'] === 'lent' ? $recv += $rem : $pay += $rem;
                $summary[$section]['remaining'] += $rem;
                $summary[$section]['paid'] += (int)$p['paid_sum'];
                $summary[$section]['total'] += (int)$p['total'];
                $summary[$section]['remaining_n'] += (int)($p['remaining_n'] ?? 0);
                $summary[$section]['paid_n'] += (int)($p['paid_n'] ?? 0);
                $summary[$section]['active_count']++;
                $summary[$section]['next_installment_amount'] += (int)($p['next_installment_amount'] ?? 0);
            }
        }
        return [
            'plans' => array_map(fn($p) => $this->plan($p), $rows),
            'to_receive' => $recv,
            'to_pay' => $pay,
            'summary' => $summary,
        ];
    }

    public function create(ApiContext $c): array
    {
        $in = [
            'kind' => $c->str('kind', 'loan'), 'direction' => $c->str('direction', 'lent'), 'title' => $c->str('title'),
            'contact_id' => $c->int('contact_id', 0, 0), 'first_due' => $c->str('first_due'), 'count' => $c->int('count', 1, 0, 1000),
            'remind_before' => $c->int('remind_before', 1, -1, 1000),
            'account_scope' => $c->str('account_scope', 'personal'),
            'shared' => (bool)($c->body['shared'] ?? true), 'in_ledger' => (bool)($c->body['in_ledger'] ?? true),
            'ref_no' => $c->str('ref_no'), 'note' => $c->str('note'),
        ];
        if (isset($c->body['parts']) && is_array($c->body['parts'])) {
            $in['parts'] = array_map(fn($p) => [
                'due' => (string)($p['due'] ?? ''),
                'amount' => is_numeric($p['amount'] ?? null) ? (int)$p['amount'] : (Money::parse((string)($p['amount_text'] ?? '')) ?? 0),
            ], array_slice($c->body['parts'], 0, 200));
        } elseif ($c->has('amount') || $c->has('amount_text')) {
            $in['amount'] = $this->money($c, 'amount');
        } else {
            $in['total'] = $this->money($c, 'total');
        }
        return $this->full($this->svc()->create($c->userId(), $in), false);
    }

    public function detail(ApiContext $c): array
    {
        return $this->full($this->svc()->detail($c->userId(), $c->id()), false);
    }

    public function update(ApiContext $c): array
    {
        $in = [
            'kind' => $c->str('kind'),
            'direction' => $c->str('direction'),
            'title' => $c->str('title'),
            'contact_id' => $c->int('contact_id', 0, 0),
            'remind_before' => $c->int('remind_before', 1, -1, 1000),
            'shared' => (bool)($c->body['shared'] ?? true),
            'in_ledger' => (bool)($c->body['in_ledger'] ?? true),
            'account_scope' => $c->str('account_scope', 'personal'),
            'first_due' => $c->str('first_due'),
            'ref_no' => $c->str('ref_no'),
            'note' => $c->str('note'),
        ];
        return $this->full($this->svc()->update($c->userId(), $c->id(), $in), false);
    }

    public function cancel(ApiContext $c): array
    {
        $this->svc()->cancel($c->userId(), $c->id());
        return ['ok' => true];
    }

    public function upcoming(ApiContext $c): array
    {
        $scope = $c->str('scope');
        $mine = $this->repo()->upcoming($c->userId(), 20);
        $shared = $this->repo()->upcomingShared($c->userId(), 20);
        if (in_array($scope, ['personal', 'family'], true)) {
            $mine = array_values(array_filter($mine, static fn($i) => (string)($i['account_scope'] ?? 'personal') === $scope));
            $shared = array_values(array_filter($shared, static fn($i) => (string)($i['account_scope'] ?? 'personal') === $scope));
        }
        $fmt = function (array $i, bool $friend): array {
            return [
                'id' => (int)$i['id'], 'plan_id' => (int)$i['plan_id'], 'seq' => (int)$i['seq'], 'n_parts' => (int)$i['n_parts'],
                'title' => (string)$i['title'], 'kind_label' => PlanView::kind((string)$i['kind']),
                'account_scope' => (string)($i['account_scope'] ?? 'personal'),
                'contact_name' => $i['contact_name'] ?? null,
                'side' => ($i['direction'] === 'lent') !== $friend ? 'receive' : 'pay',
                'amount' => (int)$i['amount'], 'status' => (string)$i['status'],
                'due' => (string)$i['due_date'], 'label' => Jalali::longIso((string)$i['due_date']), 'days' => PlanView::daysUntil((string)$i['due_date']),
                'friend' => $friend,
                'can_claim' => $friend && $i['direction'] === 'lent' && $i['status'] === 'pending',
            ];
        };
        return [
            'mine' => array_map(fn($i) => $fmt($i, false), $mine),
            'shared' => array_map(fn($i) => $fmt($i, true), $shared),
        ];
    }

    public function paid(ApiContext $c): array
    {
        $r = $this->svc()->markPaid($c->userId(), $c->id());
        return $this->full($r['plan'], false) + ['closed' => $r['closed']];
    }

    public function undo(ApiContext $c): array
    {
        $part = $this->repo()->part($c->id()) ?? throw new UserError('این قسط پیدا نشد.');
        $this->svc()->undoPaid($c->userId(), $c->id());
        return $this->full($this->svc()->detail($c->userId(), (int)$part['plan_id']), false);
    }

    public function reject(ApiContext $c): array
    {
        $part = $this->repo()->part($c->id()) ?? throw new UserError('این قسط پیدا نشد.');
        $this->svc()->rejectClaim($c->userId(), $c->id());
        return $this->full($this->svc()->detail($c->userId(), (int)$part['plan_id']), false);
    }

    public function claim(ApiContext $c): array
    {
        $part = $this->svc()->claim($c->userId(), $c->id());
        return $this->full($this->svc()->sharedDetail($c->userId(), (int)$part['plan_id']), true);
    }

    public function sharedPlans(ApiContext $c): array
    {
        $rows = $this->svc()->sharedWith($c->userId());
        $scope = $c->str('scope');
        if (in_array($scope, ['personal', 'family'], true)) {
            $rows = array_values(array_filter($rows, static fn($p) => (string)($p['account_scope'] ?? 'personal') === $scope));
        }
        $plans = array_map(fn($p) => $this->plan($p, true), $rows);
        $summary = [
            'receive' => ['remaining' => 0, 'paid' => 0, 'total' => 0, 'remaining_n' => 0, 'paid_n' => 0, 'active_count' => 0, 'next_installment_amount' => 0],
            'pay' => ['remaining' => 0, 'paid' => 0, 'total' => 0, 'remaining_n' => 0, 'paid_n' => 0, 'active_count' => 0, 'next_installment_amount' => 0],
        ];
        foreach ($plans as $p) {
            if (!$p['closed']) {
                $section = $p['side'];
                $summary[$section]['remaining'] += $p['remaining'];
                $summary[$section]['paid'] += $p['paid'];
                $summary[$section]['total'] += $p['total'];
                $summary[$section]['remaining_n'] += $p['remaining_n'];
                $summary[$section]['paid_n'] += $p['paid_n'];
                $summary[$section]['active_count']++;
                $summary[$section]['next_installment_amount'] += $p['next_installment_amount'];
            }
        }
        return ['plans' => $plans, 'summary' => $summary];
    }

    public function sharedDetail(ApiContext $c): array
    {
        return $this->full($this->svc()->sharedDetail($c->userId(), $c->id()), true);
    }
}

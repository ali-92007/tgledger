<?php
declare(strict_types=1);

namespace App\Modules\Core;

use App\Api\ApiContext;
use App\Api\ApiException;
use App\Api\ApiRouter;
use App\Core\Container;
use App\Repo\ClaimRepo;
use App\Repo\ContactRepo;
use App\Repo\IssuerProfileRepo;
use App\Repo\TransactionRepo;
use App\Repo\UserRepo;
use App\Service\BotInfo;
use App\Service\ClaimService;
use App\Service\ExportService;
use App\Service\LedgerService;
use App\Service\LinkService;
use App\Service\SettlementService;
use App\Support\Jalali;
use App\Support\Fa;
use App\Support\Money;
use App\Support\UserError;
use App\Telegram\Api as TelegramApi;
use App\Telegram\TelegramException;

/**
 * Mini-app endpoints for the Core module. Thin: everything goes through the same services the bot uses,
 * so rules (ownership, limits, events/notifications) are identical on both channels.
 */
final class CoreApi
{
    public function __construct(private Container $di)
    {
    }

    public function issuerProfile(ApiContext $c): array
    {
        return ['profile' => $this->issuerProfiles()->find($c->userId()) ?? [
            'company_name' => '',
            'phone' => '',
            'address' => '',
            'logo_data' => null,
        ]];
    }

    public function saveIssuerProfile(ApiContext $c): array
    {
        foreach (['company_name', 'phone', 'address', 'logo_data'] as $field) {
            if ($c->has($field) && !is_string($c->body[$field] ?? null)) {
                throw new UserError('مقدار «' . $field . '» باید متن باشد.');
            }
        }
        $profile = $this->issuerProfiles()->save(
            $c->userId(),
            $c->str('company_name'),
            $c->str('phone'),
            $c->str('address'),
            $c->has('logo_data') ? $c->str('logo_data') : null
        );
        return ['profile' => $profile];
    }

    public function register(ApiRouter $r): void
    {
        $r->get('/me', [$this, 'me']);
        $r->get('/issuer-profile', [$this, 'issuerProfile']);
        $r->post('/issuer-profile', [$this, 'saveIssuerProfile']);

        $r->get('/people', [$this, 'people']);
        $r->post('/people', [$this, 'createPerson']);
        $r->get('/people/{id}', [$this, 'personDetail']);
        $r->post('/people/{id}/update', [$this, 'updatePerson']);
        $r->post('/people/{id}/invoices', [$this, 'createOrganizationInvoice']);
        $r->post('/people/{id}/remind', [$this, 'remindPerson']);
        $r->post('/people/{id}/delete', [$this, 'deletePerson']);
        $r->post('/people/{id}/invite', [$this, 'invite']);
        $r->post('/people/{id}/unlink', [$this, 'unlink']);
        $r->post('/people/{id}/members/{memberId}/remove', [$this, 'removeMember']);
        $r->post('/people/{id}/members/{memberId}/trust', [$this, 'setTrusted']);
        $r->post('/people/{id}/settle', [$this, 'settle']);
        $r->get('/people/{id}/settlements', [$this, 'settlements']);

        $r->get('/transactions', [$this, 'transactions']);
        $r->get('/monthly-flow', [$this, 'monthlyFlow']);
        $r->post('/transactions', [$this, 'createTransaction']);
        $r->post('/transactions/{id}/void', [$this, 'voidTransaction']);

        $r->get('/shared', [$this, 'shared']);
        $r->get('/shared/{id}', [$this, 'sharedDetail']);
        $r->post('/shared/{id}/leave', [$this, 'leave']);

        $r->get('/claims', [$this, 'claims']);
        $r->post('/claims', [$this, 'createClaim']);
        $r->post('/claims/{id}/approve', [$this, 'approveClaim']);
        $r->post('/claims/{id}/reject', [$this, 'rejectClaim']);

        $r->post('/export', [$this, 'export']);
    }

    // ---- shortcuts ---------------------------------------------------------------------------

    private function users(): UserRepo { return $this->di->get(UserRepo::class); }
    private function contacts(): ContactRepo { return $this->di->get(ContactRepo::class); }
    private function issuerProfiles(): IssuerProfileRepo { return $this->di->get(IssuerProfileRepo::class); }
    private function ledger(): LedgerService { return $this->di->get(LedgerService::class); }
    private function claimRepo(): ClaimRepo { return $this->di->get(ClaimRepo::class); }

    // ---- serializers (the JSON contract the frontend relies on) --------------------------------

    /** @param array<string,mixed> $p */
    private function person(array $p, ?int $balance = null, bool $includeLogo = false): array
    {
        $linkedName = null;
        if (($p['contact_type'] ?? 'person') === 'person' && $p['linked_user_id'] !== null) {
            $linkedName = UserRepo::displayName($this->users()->find((int)$p['linked_user_id']));
        }
        $memberCount = array_key_exists('member_count', $p)
            ? (int)$p['member_count']
            : $this->contacts()->memberCount((int)$p['id']);
        $type = (string)($p['contact_type'] ?? 'person');
        $result = [
            'id' => (int)$p['id'],
            'name' => (string)$p['name'],
            'contact_type' => $type,
            'account_scope' => (string)($p['account_scope'] ?? 'personal'),
            'balance' => $balance ?? (int)($p['balance'] ?? 0),
            'tx_count' => (int)($p['tx_count'] ?? 0),
            'linked' => $memberCount > 0,
            'member_count' => $memberCount,
            'linked_name' => $linkedName,
            'notify' => (bool)$p['notify'],
            'invoice_note' => $type === 'organization' ? (string)($p['invoice_note'] ?? '') : null,
            'phone' => $type === 'organization' ? (string)($p['phone'] ?? '') : null,
            'address' => $type === 'organization' ? (string)($p['address'] ?? '') : null,
        ];
        if ($includeLogo && $type === 'organization') {
            $result['logo_data'] = $p['logo_data'] ?? null;
        }
        return $result;
    }

    /** @param array<string,mixed> $t */
    private function tx(array $t): array
    {
        $ts = (int)$t['created_at'];
        return [
            'id' => (int)$t['id'],
            'type' => (string)$t['type'],
            'delta' => (int)$t['delta'],
            'amount' => abs((int)$t['delta']),
            'reason' => $t['reason'] !== null ? (string)$t['reason'] : null,
            'source' => (string)($t['source'] ?? 'manual'),
            'running' => isset($t['running']) ? (int)$t['running'] : null,
            'contact_id' => (int)$t['contact_id'],
            'contact_name' => (string)($t['contact_name'] ?? ''),
            'created_at' => $ts,
            'day' => Jalali::long($ts),
            'date' => Jalali::date($ts),
            'time' => Jalali::time($ts),
        ];
    }

    /** @param array{rows:list<array<string,mixed>>,page:int,pages:int,total:int} $page */
    private function txPage(array $page): array
    {
        return [
            'rows' => array_map([$this, 'tx'], $page['rows']),
            'page' => $page['page'], 'pages' => $page['pages'], 'total' => $page['total'],
        ];
    }

    private function amount(ApiContext $c): int
    {
        if ($c->has('amount') && is_numeric($c->body['amount'] ?? null)) {
            return (int)$c->body['amount'];
        }
        $text = $c->str('amount_text');
        $v = $text !== '' ? Money::parse($text) : null;
        return $v ?? throw new UserError('مبلغ نامعتبر است.');
    }

    /** ?scope= open (default) | all | <settlementId> → null | 'all' | int */
    private function scope(ApiContext $c): int|string|null
    {
        $v = $c->str('scope', 'open');
        return match (true) {
            $v === '' || $v === 'open' => null,
            $v === 'all' => 'all',
            ctype_digit($v) && (int)$v > 0 => (int)$v,
            default => throw new UserError('بازه‌ی گزارش نامعتبر است.'),
        };
    }

    private function settlementRow(array $s): array
    {
        return [
            'id' => (int)$s['id'],
            'contact_id' => (int)$s['contact_id'],
            'title' => (string)$s['title'],
            'tx_count' => (int)$s['tx_count'],
            'total_add' => (int)$s['total_add'],
            'total_sub' => (int)$s['total_sub'],
            'from' => $s['first_at'] !== null ? Jalali::long((int)$s['first_at']) : null,
            'to' => $s['last_at'] !== null ? Jalali::long((int)$s['last_at']) : null,
            'day' => Jalali::long((int)$s['created_at']),
            'created_at' => (int)$s['created_at'],
        ];
    }

    private function ownedPerson(ApiContext $c, ?int $id = null): array
    {
        return $this->contacts()->find($c->userId(), $id ?? $c->id()) ?? throw new ApiException('این شخص پیدا نشد.', 404);
    }

    /**
     * Resolve an owner or trusted-member account for ledger writes.
     * @return array{contact:array<string,mixed>,owner_id:int}
     */
    private function writablePerson(ApiContext $c, int $id, bool $userError = false): array
    {
        if ($contact = $this->contacts()->find($c->userId(), $id)) {
            return ['contact' => $contact, 'owner_id' => $c->userId()];
        }
        $shared = $this->contacts()->findShared($c->userId(), $id);
        if ($shared !== null && (bool)$shared['trusted']) {
            $contact = $this->contacts()->raw($id);
            if ($contact !== null && $contact['archived_at'] === null) {
                return ['contact' => $contact, 'owner_id' => (int)$shared['owner_id']];
            }
        }
        if ($userError) {
            throw new UserError('این شخص پیدا نشد.');
        }
        throw new ApiException('این شخص پیدا نشد.', 404);
    }

    /** @return list<array<string,mixed>> */
    private function ownerMembers(ApiContext $c, int $contactId): array
    {
        return array_map(static function (array $member): array {
            $member['trusted'] = (bool)$member['trusted'];
            return $member;
        }, $this->contacts()->membersForOwner($c->userId(), $contactId));
    }

    // ---- handlers ----------------------------------------------------------------------------

    public function me(ApiContext $c): array
    {
        $s = $this->ledger()->summary($c->userId());
        return [
            'user' => [
                'id' => $c->userId(),
                'name' => UserRepo::displayName($c->user),
                'username' => $c->user['username'],
                'plan' => $c->user['plan'],
            ],
            'browser_session' => $c->sessionHash !== null,
            'summary' => ['receivable' => $s['receivable'], 'payable' => $s['payable'], 'net' => $s['net'], 'count' => count($s['people'])],
            'pending' => $this->claimRepo()->pendingCount($c->userId()),
            'shared' => count($this->contacts()->sharedFor($c->userId())),
            'bot' => $this->di->get(BotInfo::class)->username(),
        ];
    }

    public function people(ApiContext $c): array
    {
        $scope = $c->str('scope');
        $accountScope = in_array($scope, ['personal', 'family'], true) ? $scope : null;
        return ['people' => array_map([$this, 'person'], $this->contacts()->listWithBalance($c->userId(), $accountScope))];
    }

    public function createPerson(ApiContext $c): array
    {
        $type = $c->str('contact_type', 'person');
        $phone = $this->bodyText($c, 'phone');
        $address = $this->bodyText($c, 'address');
        $logoData = $this->bodyText($c, 'logo_data');
        $accountScope = $c->str('account_scope', 'personal');
        if (!in_array($accountScope, ['personal', 'family'], true)) {
            throw new UserError('حوزه حساب نامعتبر است.');
        }
        if ($type !== 'organization' && ($phone !== '' || $address !== '' || $logoData !== '')) {
            throw new UserError('تلفن، نشانی و لوگو فقط برای سازمان‌ها قابل ثبت است.');
        }
        $p = $this->contacts()->create($c->userId(), $c->str('name'), $type, $phone, $address, $logoData, $accountScope);
        return ['person' => $this->person($p, 0)];
    }

    /** GET /people/{id} */
    public function personDetail(ApiContext $c): array
    {
        $p = $this->ownedPerson($c);
        $scope = $this->scope($c);
        $page = $this->ledger()->statementPage($c->userId(), (int)$p['id'], $c->int('page', 1, 1), $c->int('per', 20, 1, 50), $scope);
        $svc = $this->di->get(SettlementService::class);
        return [
            'person' => $this->person($p, $this->ledger()->balance((int)$p['id']), true),
            'members' => $this->ownerMembers($c, (int)$p['id']),
            'transactions' => $this->txPage($page),
            'scope' => $scope === null ? 'open' : (string)$scope,
            'settle' => $svc->status($c->userId(), (int)$p['id']),
            'settlements' => array_map([$this, 'settlementRow'], $svc->list($c->userId(), (int)$p['id'])),
        ];
    }

    /** POST /people/{id}/settle {title} — only when the open period nets to zero. */
    public function settle(ApiContext $c): array
    {
        $p = $this->ownedPerson($c);
        $row = $this->di->get(SettlementService::class)->settle($c->userId(), (int)$p['id'], $c->str('title'));
        return ['settlement' => $this->settlementRow($row), 'balance' => $this->ledger()->balance((int)$p['id'])];
    }

    public function settlements(ApiContext $c): array
    {
        $p = $this->ownedPerson($c);
        return ['settlements' => array_map([$this, 'settlementRow'], $this->di->get(SettlementService::class)->list($c->userId(), (int)$p['id']))];
    }

    public function updatePerson(ApiContext $c): array
    {
        $p = $this->ownedPerson($c);
        $this->di->get(\App\Core\Database::class)->transaction(function () use ($c, $p): void {
            if ($c->has('name')) {
                $this->contacts()->rename($c->userId(), (int)$p['id'], $c->str('name'));
            }
            if ($c->has('account_scope')) {
                $this->contacts()->setAccountScope($c->userId(), (int)$p['id'], $c->str('account_scope'));
            }
            if ($c->has('notify')) {
                $this->contacts()->setNotify($c->userId(), (int)$p['id'], (bool)($c->body['notify'] ?? false));
            }
            if ($c->has('invoice_note')) {
                if (!is_string($c->body['invoice_note'] ?? null)) {
                    throw new UserError('توضیحات فاکتور باید متن باشد.');
                }
                $this->contacts()->setInvoiceNote($c->userId(), (int)$p['id'], $c->body['invoice_note']);
            }
            if ($c->has('phone') || $c->has('address')) {
                $phone = $c->has('phone') ? $this->bodyText($c, 'phone') : (string)($p['phone'] ?? '');
                $address = $c->has('address') ? $this->bodyText($c, 'address') : (string)($p['address'] ?? '');
                $this->contacts()->setOrganizationDetails($c->userId(), (int)$p['id'], $phone, $address);
            }
            if ($c->has('logo_data')) {
                $this->contacts()->setOrganizationLogo($c->userId(), (int)$p['id'], $this->bodyText($c, 'logo_data'));
            }
        });
        $p = $this->ownedPerson($c);
        return ['person' => $this->person($p, $this->ledger()->balance((int)$p['id']), true)];
    }

    private function bodyText(ApiContext $c, string $key): string
    {
        if (!$c->has($key)) {
            return '';
        }
        if (!is_string($c->body[$key] ?? null)) {
            throw new UserError('مقدار «' . $key . '» باید متن باشد.');
        }
        return $c->body[$key];
    }

    public function createOrganizationInvoice(ApiContext $c): array
    {
        $access = $this->writablePerson($c, $c->id());
        $person = $access['contact'];
        if ($person['contact_type'] !== 'organization') {
            throw new UserError('صدور فاکتور فقط برای سازمان‌ها ممکن است.');
        }
        $items = $c->body['items'] ?? null;
        if (!is_array($items) || !array_is_list($items)) {
            throw new UserError('اقلام فاکتور نامعتبر است.');
        }
        $note = null;
        if (array_key_exists('invoice_note', $c->body)) {
            if (!is_string($c->body['invoice_note'])) {
                throw new UserError('توضیحات فاکتور باید متن باشد.');
            }
            $note = $c->body['invoice_note'];
        }
        return $this->di->get(\App\Service\OrganizationInvoiceService::class)
            ->create($access['owner_id'], (int)$person['id'], $items, $note, $c->userId());
    }

    public function remindPerson(ApiContext $c): array
    {
        $person = $this->ownedPerson($c);
        return $this->di->get(\App\Service\AccountReminderService::class)
            ->send($c->userId(), (int)$person['id']);
    }

    public function deletePerson(ApiContext $c): array
    {
        $this->contacts()->archive($c->userId(), (int)$this->ownedPerson($c)['id']);
        return ['ok' => true];
    }

    public function invite(ApiContext $c): array
    {
        $token = $this->di->get(LinkService::class)->createInvite($c->userId(), (int)$this->ownedPerson($c)['id']);
        return ['url' => $this->di->get(BotInfo::class)->link('i_' . $token)];
    }

    public function unlink(ApiContext $c): array
    {
        $this->contacts()->unlinkByOwner($c->userId(), (int)$this->ownedPerson($c)['id']);
        return ['ok' => true];
    }

    public function removeMember(ApiContext $c): array
    {
        $p = $this->ownedPerson($c);
        if ($p['contact_type'] !== 'organization'
            || !$this->contacts()->removeOrganizationMember($c->userId(), (int)$p['id'], $c->id('memberId'))) {
            throw new ApiException('عضو سازمان پیدا نشد.', 404);
        }
        return ['members' => $this->ownerMembers($c, (int)$p['id'])];
    }

    public function setTrusted(ApiContext $c): array
    {
        $p = $this->ownedPerson($c);
        $trusted = $c->body['trusted'] ?? null;
        if (!is_bool($trusted)) {
            throw new UserError('وضعیت معتمد باید روشن یا خاموش باشد.');
        }
        $this->contacts()->setTrusted($c->userId(), (int)$p['id'], $c->id('memberId'), $trusted);
        return ['members' => $this->ownerMembers($c, (int)$p['id'])];
    }

    public function transactions(ApiContext $c): array
    {
        $cid = $c->int('contact_id', 0, 0);
        if ($cid > 0) {
            $this->ownedPerson($c, $cid);
        }
        $accountScope = $c->str('account_scope');
        if ($accountScope !== '' && !in_array($accountScope, ['personal', 'family'], true)) {
            throw new UserError('حوزه حساب نامعتبر است.');
        }
        return $this->txPage($this->ledger()->statementPage(
            $c->userId(),
            $cid ?: null,
            $c->int('page', 1, 1),
            $c->int('per', 20, 1, 50),
            $this->scope($c),
            $accountScope !== '' ? $accountScope : null
        ));
    }

    public function monthlyFlow(ApiContext $c): array
    {
        $accountScope = $c->str('account_scope', 'personal');
        if (!in_array($accountScope, ['personal', 'family'], true)) {
            throw new UserError('حوزه حساب نامعتبر است.');
        }

        $today = Jalali::todayIso();
        [$currentYear, $currentMonth] = array_slice(Jalali::fromIso($today), 0, 2);
        $month = $c->str('month');
        if ($month === '') {
            $year = $currentYear;
            $monthNumber = $currentMonth;
        } elseif (preg_match('/^(\d{4})-(\d{2})$/', $month, $matches)) {
            $year = (int)$matches[1];
            $monthNumber = (int)$matches[2];
        } else {
            throw new UserError('ماه نامعتبر است.');
        }

        $firstDay = Jalali::toIso($year, $monthNumber, 1);
        if ($firstDay === null || $year > $currentYear || ($year === $currentYear && $monthNumber > $currentMonth)) {
            throw new UserError('ماه انتخاب‌شده معتبر نیست.');
        }
        $nextFirstDay = Jalali::addMonthsIso($firstDay, 1);
        $timezone = new \DateTimeZone('Asia/Tehran');
        $from = (new \DateTimeImmutable($firstDay . ' 00:00:00', $timezone))->getTimestamp();
        $until = (new \DateTimeImmutable($nextFirstDay . ' 00:00:00', $timezone))->getTimestamp();
        $daysElapsed = $year === $currentYear && $monthNumber === $currentMonth
            ? Jalali::fromIso($today)[2]
            : Jalali::monthLength($year, $monthNumber);

        $totals = $this->di->get(TransactionRepo::class)->monthlyFlow($c->userId(), $from, $until, $accountScope);
        $months = [];
        $monthNames = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
        for ($offset = 0; $offset < 12; $offset++) {
            $index = $currentYear * 12 + $currentMonth - 1 - $offset;
            $optionYear = intdiv($index, 12);
            $optionMonth = $index % 12 + 1;
            $months[] = [
                'value' => sprintf('%04d-%02d', $optionYear, $optionMonth),
                'label' => $monthNames[$optionMonth - 1] . ' ' . Fa::digits((string)$optionYear),
            ];
        }

        $depositAverage = $totals['deposit_count'] > 0 ? (int)round($totals['deposits'] / $totals['deposit_count']) : 0;
        $withdrawalAverage = $totals['withdrawal_count'] > 0 ? (int)round($totals['withdrawals'] / $totals['withdrawal_count']) : 0;
        return [
            'month' => sprintf('%04d-%02d', $year, $monthNumber),
            'month_label' => $monthNames[$monthNumber - 1] . ' ' . Fa::digits((string)$year),
            'months' => $months,
            'account_scope' => $accountScope,
            'days_elapsed' => $daysElapsed,
            'deposit' => [
                'total' => $totals['deposits'],
                'count' => $totals['deposit_count'],
                'average_per_transaction' => $depositAverage,
                'daily_average' => (int)round($totals['deposits'] / max(1, $daysElapsed)),
            ],
            'withdrawal' => [
                'total' => $totals['withdrawals'],
                'count' => $totals['withdrawal_count'],
                'average_per_transaction' => $withdrawalAverage,
                'daily_average' => (int)round($totals['withdrawals'] / max(1, $daysElapsed)),
            ],
            'net' => $totals['deposits'] - $totals['withdrawals'],
            'transaction_count' => $totals['deposit_count'] + $totals['withdrawal_count'],
        ];
    }

    public function createTransaction(ApiContext $c): array
    {
        $type = $c->str('type');
        if (!in_array($type, ['add', 'sub'], true)) {
            throw new UserError('نوع تراکنش باید add یا sub باشد.');
        }
        $invoiceNote = null;
        if (array_key_exists('invoice_note', $c->body)) {
            if (!is_string($c->body['invoice_note'])) {
                throw new UserError('توضیحات فاکتور باید متن باشد.');
            }
            $invoiceNote = $c->body['invoice_note'];
        }
        $access = $this->writablePerson($c, $c->int('contact_id'), true);
        $res = $this->ledger()->record(
            $access['owner_id'],
            (int)$access['contact']['id'],
            $type,
            $this->amount($c),
            $c->str('reason') ?: null,
            createdBy: $c->userId(),
            invoiceNote: $invoiceNote
        );
        $row = $this->di->get(TransactionRepo::class)->findOwned($access['owner_id'], $res['id']);
        return [
            'transaction' => $this->tx($row ?? []),
            'balance' => $res['balance'],
            'person' => $this->person($res['contact'], $res['balance']),
        ];
    }

    public function voidTransaction(ApiContext $c): array
    {
        $res = $this->ledger()->void($c->userId(), $c->id());
        if ($res === null) {
            throw new ApiException('این تراکنش پیدا نشد یا قبلاً لغو شده.', 404);
        }
        return ['balance' => (int)$res['balance'], 'contact_id' => (int)$res['contact_id']];
    }

    // ---- friend side -------------------------------------------------------------------------

    private function account(array $s): array
    {
        $organization = ($s['contact_type'] ?? 'person') === 'organization';
        return [
            'id' => (int)$s['id'],
            'owner' => ['id' => (int)$s['owner_id'], 'name' => UserRepo::displayName($s)],
            'name' => $organization ? (string)$s['name'] : UserRepo::displayName($s),
            'contact_type' => $organization ? 'organization' : 'person',
            'balance' => (int)$s['balance'],
            'trusted' => (bool)($s['trusted'] ?? false),
        ];
    }

    public function shared(ApiContext $c): array
    {
        return ['accounts' => array_map([$this, 'account'], $this->contacts()->sharedFor($c->userId()))];
    }

    public function sharedDetail(ApiContext $c): array
    {
        $s = $this->contacts()->findShared($c->userId(), $c->id()) ?? throw new ApiException('این حساب فعال نیست.', 404);
        $page = $this->ledger()->sharedStatementPage($c->userId(), $c->id(), $c->int('page', 1, 1), $c->int('per', 20, 1, 50));
        return ['account' => $this->account($s), 'transactions' => $this->txPage($page)];
    }

    public function leave(ApiContext $c): array
    {
        if (!$this->contacts()->unlinkByFriend($c->userId(), $c->id())) {
            throw new ApiException('این حساب فعال نیست.', 404);
        }
        return ['ok' => true];
    }

    // ---- claims ------------------------------------------------------------------------------

    private function claim(array $cl): array
    {
        return [
            'id' => (int)$cl['id'],
            'status' => (string)$cl['status'],
            'amount' => (int)$cl['amount'],
            'reason' => $cl['reason'] !== null ? (string)$cl['reason'] : null,
            'contact_id' => (int)$cl['contact_id'],
            'contact_name' => (string)$cl['contact_name'],
            'claimant' => UserRepo::displayName($this->users()->find((int)$cl['claimant_id'])),
            'balance' => $this->ledger()->balance((int)$cl['contact_id']),
            'day' => Jalali::long((int)$cl['created_at']),
            'time' => Jalali::time((int)$cl['created_at']),
        ];
    }

    public function claims(ApiContext $c): array
    {
        return ['claims' => array_map([$this, 'claim'], $this->claimRepo()->pendingFor($c->userId()))];
    }

    public function createClaim(ApiContext $c): array
    {
        $claim = $this->di->get(ClaimService::class)->create($c->userId(), $c->int('contact_id'), $this->amount($c), $c->str('reason') ?: null);
        return ['claim_id' => (int)$claim['id'], 'status' => 'pending'];
    }

    public function approveClaim(ApiContext $c): array
    {
        $r = $this->di->get(ClaimService::class)->approve($c->userId(), $c->id());
        return ['balance' => (int)$r['tx']['balance'], 'contact_id' => (int)$r['claim']['contact_id']];
    }

    public function rejectClaim(ApiContext $c): array
    {
        $this->di->get(ClaimService::class)->reject($c->userId(), $c->id());
        return ['ok' => true];
    }

    // ---- export ------------------------------------------------------------------------------

    /** Sends the file to the user's private chat with the bot (reliable inside the Telegram webview). */
    public function export(ApiContext $c): array
    {
        $cid = $c->int('contact_id', 0, 0);
        $format = $c->str('format', 'excel');
        $file = $this->di->get(ExportService::class)->ledger($c->userId(), $cid ?: null, $this->scope($c), $format);
        try {
            $this->di->get(TelegramApi::class)->call('sendDocument', [
                'chat_id' => $c->userId(),
                'document' => new \CURLFile($file['path'], $format === 'pdf' ? 'application/pdf' : '', $file['filename']),
                'caption' => '📤 ' . $file['rows'] . ' تراکنش',
            ]);
        } catch (TelegramException) {
            throw new UserError('فایل ارسال نشد. یک بار ربات را در چت خصوصی استارت کن و دوباره امتحان کن.');
        } finally {
            if (is_file($file['path'])) {
                @unlink($file['path']);
            }
        }
        return ['ok' => true, 'rows' => $file['rows']];
    }
}

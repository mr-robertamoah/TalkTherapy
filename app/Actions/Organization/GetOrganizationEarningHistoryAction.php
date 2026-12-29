<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Actions\PaymentHistory\ApplyPaymentHistoryFiltersAction;
use App\DTOs\OrganizationDTO;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Exceptions\PaymentHistoryException;
use App\Models\Counsellor;
use App\Models\OrganizationEarning;
use App\Models\OrganizationPayout;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

// SCRUM-546 (P8-6): the provider organisation revenue page's lists, for its owners and admins only (checked here, as
// GetOrganizationFinancedTransactionsAction does, so no caller can skip it).
//
// - `earnings`: the organisation's revenue shares as totals -- one row per calendar month (UTC), counsellor, currency,
//   status and share %, with how many shares and their base and amount. Never one row per payment: a share row links to
//   the counsellor's own private client (transaction_id, counsellor_id, its timestamp), so nothing here reads a
//   transaction, a therapy, a session, a refund or a client -- only organization_earnings' own columns (SCRUM-542
//   security review).
// - `payouts`: the organisation's payouts, one row each.
//
// Both take the shared payment-history filters (ApplyPaymentHistoryFiltersAction: inclusive days on created_at and a
// status), `earnings` also a counsellor; 20 a page, newest first.
//
// SCRUM-567 (SCRUM-561 M5): rows made while payments were simulated are listed among the real ones, in order, and
// labelled (isSimulated) -- the earnings rows are also grouped by the flag, so a month's total never adds a simulated
// share to a real one. The balances keep them in their own section (GetOrganizationRevenueSummaryAction).
class GetOrganizationEarningHistoryAction extends Action
{
    public const KIND_EARNINGS = 'earnings';

    public const KIND_PAYOUTS = 'payouts';

    public const KINDS = [self::KIND_EARNINGS, self::KIND_PAYOUTS];

    public const PER_PAGE = 20;

    public function execute(OrganizationDTO $dto, PaymentHistoryDTO $filters): LengthAwarePaginator
    {
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        return $this->kind($filters) === self::KIND_PAYOUTS
            ? $this->payouts($dto, $filters)
            : $this->earnings($dto, $filters);
    }

    /** @return array<int, string> the statuses a row of this kind can have */
    public static function statuses(string $kind): array
    {
        return $kind === self::KIND_PAYOUTS ? CounsellorPayoutStatusEnum::values() : OrganizationEarningStatusEnum::values();
    }

    // The counsellor filter's options: every counsellor this organisation has taken a share from (id and name only --
    // a counsellor's name is professional information), whoever they are affiliated with now.
    /**
     * @return array<int, array{id: int, name: string}>
     */
    public function counsellors(OrganizationDTO $dto): array
    {
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        return Counsellor::withTrashed()
            ->whereIn('id', OrganizationEarning::query()->select('counsellor_id')->where('organization_id', $dto->organization->id))
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn (Counsellor $counsellor) => ['id' => $counsellor->id, 'name' => $counsellor->name])
            ->all();
    }

    private function kind(PaymentHistoryDTO $filters): string
    {
        $kind = $filters->kind ?? self::KIND_EARNINGS;

        if (! in_array($kind, self::KINDS, true)) {
            throw new PaymentHistoryException('Choose earnings or payouts.', 422);
        }

        return $kind;
    }

    private function payouts(OrganizationDTO $dto, PaymentHistoryDTO $filters): LengthAwarePaginator
    {
        $apply = ApplyPaymentHistoryFiltersAction::new();
        $query = OrganizationPayout::query()
            ->where('organization_id', $dto->organization->id)
            ->select(['id', 'reference', 'amount', 'currency', 'status', 'failure_reason', 'is_simulated', 'created_at', 'updated_at']);

        return $apply->order($apply->filter($query, $filters, self::statuses(self::KIND_PAYOUTS)))
            ->paginate(self::PER_PAGE, ['*'], 'page', $filters->page);
    }

    // Grouped rows (stdClass): month, counsellor_id, counsellor_name, currency, status, share_bps, is_simulated, shares,
    // base_total, amount_total. Newest month first, then by counsellor, currency, status, share % and real before
    // simulated, so paging is stable.
    private function earnings(OrganizationDTO $dto, PaymentHistoryDTO $filters): LengthAwarePaginator
    {
        $month = $this->month('organization_earnings.created_at');

        $query = ApplyPaymentHistoryFiltersAction::new()->filter(
            OrganizationEarning::query()
                ->where('organization_id', $dto->organization->id)
                ->when($filters->counsellorId, fn ($query, $counsellorId) => $query->where('counsellor_id', $counsellorId)),
            $filters,
            self::statuses(self::KIND_EARNINGS),
        )->toBase();

        $paginator = $this->grouped($query, $month)
            ->orderByDesc('month')
            ->orderBy('counsellor_id')
            ->orderBy('currency')
            ->orderBy('status')
            ->orderBy('share_bps')
            ->orderBy('is_simulated')
            ->paginate(self::PER_PAGE, ['*'], 'page', $filters->page);

        $names = Counsellor::withTrashed()
            ->whereIn('id', $paginator->getCollection()->pluck('counsellor_id')->unique()->all())
            ->pluck('name', 'id');

        $paginator->getCollection()->each(function ($row) use ($names) {
            $row->counsellor_name = $names[$row->counsellor_id] ?? null;
        });

        return $paginator;
    }

    private function grouped(Builder $query, string $month): Builder
    {
        return $query
            ->selectRaw("{$month} as month, counsellor_id, currency, status, share_bps, is_simulated, count(*) as shares, sum(base_amount) as base_total, sum(amount) as amount_total")
            ->groupByRaw($month)
            ->groupBy(['counsellor_id', 'currency', 'status', 'share_bps', 'is_simulated']);
    }

    // The calendar month of a timestamp as YYYY-MM (stored in UTC, the app's timezone).
    private function month(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', {$column})"
            : "date_format({$column}, '%Y-%m')";
    }
}

<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\DTOs\OrganizationDTO;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;

// SCRUM-533: the reconciliation page's counsellor filter options -- every counsellor this organisation's own ledger
// names (the counsellor column's rule: a financed therapy's counsellor, directly or through a session, a counsellor an
// earning went to, a retainer invoice line's counsellor), whoever they are now affiliated with. Only their id and name:
// a counsellor's name is professional information, already on every row.
class GetOrganizationReconciliationCounsellorsAction extends Action
{
    /**
     * @return array<int, array{id: int, name: string}>
     */
    public function execute(OrganizationDTO $dto): array
    {
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        $organizationId = $dto->organization->id;
        $charges = fn () => Transaction::query()
            ->where('organization_id', $organizationId)
            ->where('for_type', '!=', OrganizationInvoice::class);
        $subjectIds = fn (string $type) => $charges()->where('for_type', $type)->select('for_id');

        return Counsellor::withTrashed()
            ->where(fn (Builder $query) => $query
                ->whereIn('id', CounsellorEarning::query()->select('counsellor_id')->whereIn('transaction_id', $charges()->select('id')))
                ->orWhereIn('id', Therapy::withTrashed()->select('counsellor_id')->whereIn('id', $subjectIds(Therapy::class)))
                ->orWhereIn('id', Therapy::withTrashed()->select('counsellor_id')->whereIn('id', Session::withTrashed()
                    ->select('for_id')
                    ->where('for_type', Therapy::class)
                    ->whereIn('id', $subjectIds(Session::class))))
                ->orWhereIn('id', OrganizationInvoiceLine::query()->select('counsellor_id')->whereIn(
                    'organization_invoice_id',
                    OrganizationInvoice::query()->select('id')->where('organization_id', $organizationId),
                )))
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn (Counsellor $counsellor) => ['id' => $counsellor->id, 'name' => $counsellor->name])
            ->all();
    }
}

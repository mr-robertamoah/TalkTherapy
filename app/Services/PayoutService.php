<?php

namespace App\Services;

use App\Actions\EnsureIsAdminAction;
use App\Actions\Payout\CreateCounsellorPayoutDestinationAction;
use App\Actions\Payout\EnsureCanOnboardPayoutDestinationAction;
use App\Actions\Payout\GetCounsellorPayoutOverviewAction;
use App\Actions\Payout\TriggerCounsellorPayoutAction;
use App\DTOs\GetCounsellorPayoutOverviewForAdminDTO;
use App\DTOs\GetModelsForAdminDTO;
use App\DTOs\PayoutDestinationDTO;
use App\DTOs\TriggerPayoutDTO;
use App\Exceptions\PayoutException;
use App\Http\Resources\AdminCounsellorPayoutResource;
use App\Models\CounsellorPayout;
use App\Models\CounsellorPayoutAccount;
use App\Support\AdminAuthority;
use App\Support\AdminInvolvement;
use App\Support\AdminListFilters;

class PayoutService extends Service
{
    public function onboardDestination(PayoutDestinationDTO $dto): CounsellorPayoutAccount
    {
        EnsureCanOnboardPayoutDestinationAction::new()->execute($dto);

        return CreateCounsellorPayoutDestinationAction::new()->execute($dto);
    }

    public function triggerPayout(TriggerPayoutDTO $dto): CounsellorPayout
    {
        return TriggerCounsellorPayoutAction::new()->execute($dto);
    }

    // A hard exception (matching the overview method below), not the silent-empty-result
    // convention CounsellorService::geCounsellorsForAdmin() uses -- this audit listing exposes
    // counsellor names, amounts, references, and failure reasons across EVERY counsellor, more
    // sensitive than that mirrored convention's own profile-field listing (security-engineer
    // finding: a silent empty array fails invisibly under a future refactor, with nothing to
    // catch or alert on if the guard is ever weakened or moved after the query).
    // SCRUM-554: 20 a page on the payouts page itself (history_page), filtered by status and the day it was made
    // (AdminListFilters, `history` prefix), and searched as before -- the search is the counsellor-name filter too.
    // SCRUM-569 (SCRUM-561 M7): real payouts by default; $simulated true lists the simulated ones instead (the admin
    // payouts page's Simulated tab), never the two together.
    public function getPayoutsForAdmin(GetModelsForAdminDTO $dto, AdminListFilters $list, bool $simulated = false)
    {
        EnsureIsAdminAction::new()->execute($dto, 'You must be an administrator to view payout history.');

        $query = CounsellorPayout::query()
            ->whereSimulation($simulated)
            // SCRUM-390: the counsellor's name or account, or the payout's reference.
            ->when($list->search, fn ($query, $term) => $query->where(fn ($query) => $query
                ->whereContains('reference', $term)
                ->orWhereHas('counsellor', fn ($query) => $query->whereName($term))))
            ->when($list->status, fn ($query, $status) => $query->where('status', $status))
            // SCRUM-589: a payout of a counsellor the viewer is too close to (their own or a ward's counsellor profile, or
            // one caring for them or a ward -- AdminAuthority::overCounsellor) shows only as "involved"
            // (AdminCounsellorPayoutResource), so a filter never finds it by what it hides: left out before paging.
            ->when($list->search || $list->status || $list->from || $list->to, fn ($query) => $query
                ->whereNotIn('counsellor_id', AdminInvolvement::partyCounsellorIds($dto->user)))
            ->with(['counsellor', 'initiatedBy', 'statusHistories'])
            ->latest()
            ->latest('id');

        return AdminCounsellorPayoutResource::collection($list->paginate($list->whereDateBetween($query, 'created_at')));
    }

    // Unlike the listing above, this targets one specific counsellor's private financial data --
    // an unauthorized caller gets a real 422, not a silently-empty response.
    public function getPayoutOverviewForAdmin(GetCounsellorPayoutOverviewForAdminDTO $dto): array
    {
        EnsureIsAdminAction::new()->execute($dto, "You must be an administrator to view a counsellor's payout overview.");

        if (is_null($dto->counsellor)) {
            throw new PayoutException('Counsellor not found.', 404);
        }

        // SCRUM-587 (M3): not a counsellor caring for the administrator or a ward.
        AdminAuthority::refuseIfCaredForBy($dto->user, $dto->counsellor);

        return GetCounsellorPayoutOverviewAction::new()->execute($dto->counsellor);
    }
}

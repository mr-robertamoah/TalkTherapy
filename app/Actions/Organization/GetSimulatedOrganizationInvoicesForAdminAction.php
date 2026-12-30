<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Models\OrganizationInvoice;
use App\Models\User;
use App\Support\AdminListFilters;
use App\Support\SimulatedPayments;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-569 (SCRUM-561 M7): the organisation billing page's Simulated section -- retainer invoices made while payments
// were simulated (OrganizationInvoice.is_simulated), every status, newest period first, 20 a page, filtered by status
// and organisation name (AdminListFilters, `simulated` prefix). The page's real list (organisations with a billing
// problem) counts real invoices only: a simulated invoice never suspends an organisation (SCRUM-566), so its failure is
// shown here, where it can be retried.
class GetSimulatedOrganizationInvoicesForAdminAction extends Action
{
    // Whether the section is shown: while payments are simulated, or once there is a simulated invoice
    // (SimulatedPayments::adminSectionShown()). A real server has neither.
    public static function shown(): bool
    {
        return SimulatedPayments::adminSectionShown(OrganizationInvoice::query()->whereSimulated());
    }

    public function execute(?User $user, AdminListFilters $list): LengthAwarePaginator
    {
        // As GetBillingSuspendedOrganizationsForAdminAction: re-checked here, not only by the controller.
        EnsureCanManageOrganizationBillingSuspensionAction::new()->execute($user);

        return $list->paginate(OrganizationInvoice::query()
            ->whereSimulated()
            ->when($list->status, fn ($query, $status) => $query->where('status', $status))
            ->when($list->name, fn ($query, $name) => $query->whereHas('organization', fn ($query) => $query->withTrashed()->whereContains('name', $name)))
            ->with(['organization' => fn ($query) => $query->withTrashed()])
            ->orderByDesc('period_start')
            ->latest('id'));
    }
}

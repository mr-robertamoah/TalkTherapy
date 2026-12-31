<?php

namespace App\Services;

use App\Actions\Organization\ChangeOrganizationMemberNameSharingAction;
use App\Actions\Organization\CreateOrganizationAction;
use App\Actions\Organization\EndOrganizationCounsellorAffiliationAction;
use App\Actions\Organization\EndOrganizationMembershipAction;
use App\Actions\Organization\EnsureCanChangeOrganizationIdentityAction;
use App\Actions\Organization\EnsureCanRegisterOrganizationPaymentInstrumentAction;
use App\Actions\Organization\EnsureOrganizationDataIsValidAction;
use App\Actions\Organization\EnsureUserIsOrganizationAdminAction;
use App\Actions\Organization\GetBillingSuspendedOrganizationsForAdminAction;
use App\Actions\Organization\GetMyAdministeredOrganizationsAction;
use App\Actions\Organization\GetMyOrganizationCounsellorAffiliationsAction;
use App\Actions\Organization\GetMyOrganizationMembershipsAction;
use App\Actions\Organization\GetMyOrganizationRequestQueueAction;
use App\Actions\Organization\GetMyPendingMemberApplicationsAction;
use App\Actions\Organization\GetOrganizationCounsellorsAction;
use App\Actions\Organization\GetOrganizationDirectoryAction;
use App\Actions\Organization\GetOrganizationFinancedTransactionsAction;
use App\Actions\Organization\GetOrganizationJoinLinksAction;
use App\Actions\Organization\GetOrganizationMembersAction;
use App\Actions\Organization\GetOrganizationRequestQueueAction;
use App\Actions\Organization\GetOrganizationRetainerInvoicesAction;
use App\Actions\Organization\InitiateOrganizationPaymentInstrumentRegistrationAction;
use App\Actions\Organization\LiftOrganizationBillingSuspensionAction;
use App\Actions\Organization\RetryOrganizationInvoiceSettlementAction;
use App\Actions\Organization\RevokeOrganizationJoinLinkAction;
use App\Actions\Organization\UpdateOrganizationAction;
use App\DTOs\EndOrganizationAffiliationDTO;
use App\DTOs\GetOrganizationDirectoryDTO;
use App\DTOs\OrganizationDTO;
use App\DTOs\OrganizationPaymentInstrumentDTO;
use App\DTOs\PaymentHistoryDTO;
use App\Models\Link;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationMember;
use App\Models\Transaction;
use App\Models\User;
use App\Support\AdminAuthority;
use App\Support\AdminListFilters;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class OrganizationService extends Service
{
    public function createOrganization(OrganizationDTO $dto): Organization
    {
        EnsureOrganizationDataIsValidAction::new()->execute($dto);

        return CreateOrganizationAction::new()->execute($dto);
    }

    // TT-7.3b-a/SCRUM-231: mirrors PayoutService::onboardDestination()'s shape exactly -- the
    // ensure-check is called both here AND (defense in depth) inside the action itself, so a
    // future caller of the action directly (e.g. a queued job) stays safe even without going
    // through this service first.
    public function registerPaymentInstrument(OrganizationPaymentInstrumentDTO $dto): array
    {
        EnsureCanRegisterOrganizationPaymentInstrumentAction::new()->execute($dto);

        return InitiateOrganizationPaymentInstrumentRegistrationAction::new()->execute($dto);
    }

    public function updateOrganization(OrganizationDTO $dto): Organization
    {
        // SCRUM-170: no preceding EnsureOrganizationExistsAction here -- that would throw a
        // distinct 404 before EnsureUserIsOrganizationAdminAction's own 403, reopening the
        // existence-enumeration oracle that action's own null-organization check now closes.
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        EnsureOrganizationDataIsValidAction::new()->execute($dto);

        // SCRUM-553: only an owner changes the legal name or registration number (checked again under the lock).
        EnsureCanChangeOrganizationIdentityAction::new()->execute($dto);

        return UpdateOrganizationAction::new()->execute($dto);
    }

    // Admin-only for now, matching this ticket's "admin CRUD" scope -- a broader
    // public/authenticated directory view (with a trimmed, public-safe field set) is a
    // separate, deliberate product decision, not an accidental side effect of only gating
    // writes.
    public function getOrganization(OrganizationDTO $dto): Organization
    {
        // SCRUM-170: see the comment on updateOrganization() above.
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        return $dto->organization;
    }

    // Org-scoped lists, admin-only (TT-6.6a) -- the affiliated counsellors/members themselves
    // aren't in a position to browse everyone else affiliated with the org via this endpoint.
    public function getOrganizationMembers(OrganizationDTO $dto): LengthAwarePaginator
    {
        // SCRUM-170: see the comment on updateOrganization() above.
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        return GetOrganizationMembersAction::new()->execute($dto);
    }

    // SCRUM-415: the organisation's join links, any admin's -- for its admins only (the same 403 whether
    // or not the organisation exists, SCRUM-170).
    public function getOrganizationJoinLinks(OrganizationDTO $dto): LengthAwarePaginator
    {
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        return GetOrganizationJoinLinksAction::new()->execute($dto);
    }

    public function revokeOrganizationJoinLink(OrganizationDTO $dto, mixed $linkId): Link
    {
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        return RevokeOrganizationJoinLinkAction::new()->execute($dto, $linkId);
    }

    public function getOrganizationCounsellors(OrganizationDTO $dto): LengthAwarePaginator
    {
        // SCRUM-170: see the comment on updateOrganization() above.
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        return GetOrganizationCounsellorsAction::new()->execute($dto);
    }

    // Pending applications/invites/negotiations addressed to/from this org (TT-6.5a's request
    // queue, TT-6.6d) -- admin-only, same guard as the lists above.
    public function getOrganizationRequestQueue(OrganizationDTO $dto): LengthAwarePaginator
    {
        // SCRUM-170: see the comment on updateOrganization() above -- this method shares the
        // exact same pre-fix pattern as the ticket's 4 named endpoints, even though it wasn't
        // itself named there.
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        return GetOrganizationRequestQueueAction::new()->execute($dto);
    }

    // TT-7.3b-j/SCRUM-241: org-admin reconciliation view -- same admin-only, org-scoped-list
    // shape as the two methods above (TT-6.6a), split into a pay-per-use half (this method) and a
    // retainer half (below), never merged into one query since they read from different tables
    // with different lifecycles.
    // SCRUM-529: the action checks the viewer is this organisation's admin itself -- the one place it's decided.
    public function getOrganizationFinancedTransactions(OrganizationDTO $dto, ?PaymentHistoryDTO $filters = null): LengthAwarePaginator
    {
        return GetOrganizationFinancedTransactionsAction::new()->execute($dto, $filters);
    }

    // SCRUM-533: the action checks the viewer is this organisation's admin itself (as the charges list does).
    public function getOrganizationRetainerInvoices(OrganizationDTO $dto, ?PaymentHistoryDTO $filters = null): LengthAwarePaginator
    {
        return GetOrganizationRetainerInvoicesAction::new()->execute($dto, $filters);
    }

    // The "separate, deliberate product decision" flagged above -- any authenticated user (not
    // just an org's own admins) may browse this, since it's how a counsellor/member discovers an
    // org to apply to in the first place (TT-6.6c, SCRUM-111 planning).
    public function getOrganizationDirectory(GetOrganizationDirectoryDTO $dto): LengthAwarePaginator
    {
        return GetOrganizationDirectoryAction::new()->execute($dto);
    }

    // "My organizations" (TT-6.6b) -- self-scoped, no cross-user data; no admin-gating action
    // needed since the query is already scoped to $user's own relations.
    public function getMyOrganizationCounsellorAffiliations(User $user): LengthAwarePaginator
    {
        return GetMyOrganizationCounsellorAffiliationsAction::new()->execute($user);
    }

    public function getMyOrganizationMemberships(User $user): LengthAwarePaginator
    {
        return GetMyOrganizationMembershipsAction::new()->execute($user);
    }

    public function getMyAdministeredOrganizations(User $user): LengthAwarePaginator
    {
        return GetMyAdministeredOrganizationsAction::new()->execute($user);
    }

    // SCRUM-415: self-scoped, like getMyOrganizationMemberships().
    public function getMyPendingMemberApplications(User $user): LengthAwarePaginator
    {
        return GetMyPendingMemberApplicationsAction::new()->execute($user);
    }

    // Counsellor-facing counterpart to getOrganizationRequestQueue() above (SCRUM-167/TT-6.5b) --
    // self-scoped, so no admin-gating action needed here either.
    public function getMyOrganizationRequestQueue(User $user): LengthAwarePaginator
    {
        return GetMyOrganizationRequestQueueAction::new()->execute($user);
    }

    // TT-7.3b-followup/SCRUM-245: platform-admin surface, deliberately NOT gated via
    // EnsureUserIsOrganizationAdminAction (that's for THIS org's own admins, not staff) -- the
    // read-side check lives inline in the controller (matching AdminPayoutController's own
    // convention), the two write actions below each re-check via
    // EnsureCanManageOrganizationBillingSuspensionAction independently.
    public function getBillingSuspendedOrganizationsForAdmin(?User $user, AdminListFilters $list): LengthAwarePaginator
    {
        return GetBillingSuspendedOrganizationsForAdminAction::new()->execute($user, $list);
    }

    // SCRUM-587 (M3): never an organisation of the administrator's own (AdminAuthority::refuseIfOwnOrganization).
    public function retryOrganizationInvoiceSettlement(?User $user, ?OrganizationInvoice $invoice): ?Transaction
    {
        AdminAuthority::refuseIfOwnOrganization($user, $invoice?->organization_id);

        return RetryOrganizationInvoiceSettlementAction::new()->execute($user, $invoice);
    }

    // SCRUM-587 (M3): never an organisation of the administrator's own.
    public function liftOrganizationBillingSuspension(?User $user, ?Organization $organization, ?string $reason = null): Organization
    {
        AdminAuthority::refuseIfOwnOrganization($user, $organization);

        return LiftOrganizationBillingSuspensionAction::new()->execute($user, $organization, $reason);
    }

    // SCRUM-519: an owner or admin ends a membership / a counsellor's affiliation. The authorization reads the
    // organisation from the row itself, never from the request; a missing row is the same 403 as a forbidden one.
    public function endMembership(EndOrganizationAffiliationDTO $dto): OrganizationMember
    {
        EnsureUserIsOrganizationAdminAction::new()->execute(OrganizationDTO::new()->fromArray(['user' => $dto->user, 'organization' => $dto->organizationMember?->organization]));

        return EndOrganizationMembershipAction::new()->execute($dto);
    }

    public function endCounsellorAffiliation(EndOrganizationAffiliationDTO $dto): OrganizationCounsellor
    {
        EnsureUserIsOrganizationAdminAction::new()->execute(OrganizationDTO::new()->fromArray(['user' => $dto->user, 'organization' => $dto->organizationCounsellor?->organization]));

        return EndOrganizationCounsellorAffiliationAction::new()->execute($dto);
    }

    // SCRUM-535: the member's own -- ChangeOrganizationMemberNameSharingAction checks whose membership it is.
    public function changeMemberNameSharing(User $user, ?OrganizationMember $membership, bool $share): OrganizationMember
    {
        return ChangeOrganizationMemberNameSharingAction::new()->execute($user, $membership, $share);
    }
}

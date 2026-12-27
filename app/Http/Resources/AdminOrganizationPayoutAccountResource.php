<?php

namespace App\Http\Resources;

use App\Enums\OrganizationAdminRoleEnum;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

// SCRUM-544 (P8-4): an organisation payout account waiting for a platform administrator's review (Admin/Payouts.vue) --
// Paystack's account name beside the legal name the platform VERIFIED (security review: the current legal_name can be
// changed after verification -- by an owner only since SCRUM-553, which also sends the account back here -- so it is
// shown too and flagged when it differs). The masked account number
// only, and the tax number masked to its last 4 (owners see it in full). `canReview` (and `reviewBlockedReason`) say
// whether the viewing administrator may decide it -- ReviewOrganizationPayoutAccountAction enforces the same.
// Needs organization.admins and organization.acceptedVerificationRequest loaded, and forViewer().
class AdminOrganizationPayoutAccountResource extends JsonResource
{
    private ?User $viewer = null;

    private ?array $warnings = null;

    public function forViewer(User $viewer): static
    {
        $this->viewer = $viewer;

        return $this;
    }

    // SCRUM-553: GetPayoutAccountReviewWarningsAction's entry for this account.
    public function withWarnings(?array $warnings): static
    {
        $this->warnings = $warnings;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $organization = $this->organization;
        $admins = $organization?->admins ?? collect();
        $submitterIsOwner = $this->created_by_id !== null && $this->createdBy && ! $this->createdBy->trashed()
            && $admins->contains(fn ($admin) => $admin->id === $this->created_by_id && $admin->pivot->role === OrganizationAdminRoleEnum::owner->value);
        $viewerInvolved = $this->viewer && ($this->created_by_id === $this->viewer->id || $admins->contains('id', $this->viewer->id));
        $verifiedLegalName = $organization?->verifiedLegalName();

        return [
            'id' => $this->id,
            'revision' => $this->revision,
            'organization' => [
                'id' => $organization?->id,
                'name' => $organization?->name,
                'legalName' => $organization?->legal_name,
                'verifiedLegalName' => $verifiedLegalName,
                'legalNameChangedSinceVerification' => $verifiedLegalName !== null && $verifiedLegalName !== $organization?->legal_name,
                'registrationNumber' => $organization?->registration_number,
                'isVerified' => (bool) $organization?->isVerified(),
                'isDeleted' => (bool) $organization?->trashed(),
                'canTakeRevenueShare' => (bool) $organization?->canTakeRevenueShare(),
            ],
            'type' => $this->type,
            'bankName' => $this->bank_name,
            'accountName' => $this->account_name,
            'maskedAccountNumber' => $this->masked_account_number,
            'currency' => $this->currency,
            // SCRUM-561: made while payments were simulated -- labelled wherever it is shown (SimulatedBadge).
            'isSimulated' => (bool) $this->is_simulated,
            'maskedTaxIdentificationNumber' => $this->tax_identification_number ? '**** '.Str::substr($this->tax_identification_number, -4) : null,
            'isChange' => $this->revision > 1,
            'submittedBy' => $this->createdBy?->name,
            'submitterIsOwner' => $submitterIsOwner,
            'submittedAt' => $this->updated_at,
            'canReview' => ! $viewerInvolved,
            'canApprove' => ! $viewerInvolved && $submitterIsOwner && (bool) $organization?->canTakeRevenueShare() && ! ($this->warnings['rosterBlocksApproval'] ?? false),
            'reviewBlockedReason' => $viewerInvolved ? 'You help run this organisation or submitted this account, so another administrator must review it.' : null,
            // SCRUM-553: owners/admins added, removed or re-roled since rosterSince, and how many other organisations and
            // counsellors give the same Paystack recipient (counts only -- never who, or their details).
            'rosterSince' => $this->warnings['rosterSince'] ?? null,
            'rosterChanges' => $this->warnings['rosterChanges'] ?? [],
            // An owner or admin removed or demoted in the last 72 hours, or after these details were submitted: only
            // rejection (ReviewOrganizationPayoutAccountAction::rosterRefusal()).
            'rosterBlocksApproval' => (bool) ($this->warnings['rosterBlocksApproval'] ?? false),
            'sharedWith' => $this->warnings['sharedWith'] ?? ['organizations' => 0, 'counsellors' => 0],
        ];
    }
}

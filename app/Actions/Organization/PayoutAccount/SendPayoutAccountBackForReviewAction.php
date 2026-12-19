<?php

namespace App\Actions\Organization\PayoutAccount;

use App\Actions\Action;
use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Models\Organization;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use App\Models\User;
use App\Notifications\OrganizationPayoutAccountAwaitingReviewNotification;

// SCRUM-553: after something that makes an earlier approval unsafe -- an owner changing the legal name or registration
// number (RecordOrganizationIdentityChangeAction), or an owner or admin removed or demoted
// (RecordOrganizationRosterChangeAction). The caller's transaction must ALREADY hold the organisation's row lock; this
// then locks the account (the payout job's order: organisation, then account).
// - An APPROVED or PENDING_REVIEW account goes back to PENDING_REVIEW with its revision bumped and the last decision
//   cleared: payouts are held until it is approved again (GetOrganizationPayoutHoldAction: not approved), a payout
//   already queued is refused (ProcessOrganizationPayoutJob re-checks status and revision under the same locks), and a
//   review page opened before is refused (revision). A REJECTED account is left as it is.
// - The event is recorded (organization_payout_account_events, $action), with the account's snapshot when there is one.
// - The platform administrators are told it waits for review, unless it already did.
class SendPayoutAccountBackForReviewAction extends Action
{
    /**
     * @return array{account: ?OrganizationPayoutAccount, sentBack: bool}
     */
    public function execute(Organization $organization, ?User $actor, string $action, string $reason, bool $recordWithoutAccount = true): array
    {
        $account = OrganizationPayoutAccount::query()->where('organization_id', $organization->id)->lockForUpdate()->first();
        $wasAwaitingReview = (bool) $account?->isPendingReview();
        $sentBack = $account !== null && ($account->isApproved() || $account->isPendingReview());

        if ($sentBack) {
            $account->fill([
                'status' => OrganizationPayoutAccountStatusEnum::pendingReview->value,
                'revision' => $account->revision + 1,
                'reviewed_by_id' => null,
                'reviewed_at' => null,
                'rejection_reason' => null,
                'usable_from' => null,
            ])->save();
        }

        if ($sentBack || $recordWithoutAccount) {
            OrganizationPayoutAccountEvent::recordOrganizationEvent($organization, $account, $action, $actor, $reason);
        }

        if ($sentBack && ! $wasAwaitingReview) {
            NotifyPlatformAdminsOfPayoutAccountReviewAction::new()->execute($organization, new OrganizationPayoutAccountAwaitingReviewNotification(
                $organization, $account, changed: true, sentBackBecause: $action,
            ));
        }

        return ['account' => $account, 'sentBack' => $sentBack];
    }
}

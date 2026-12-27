<?php

namespace App\Actions\Organization\PayoutAccount;

use App\Actions\Action;
use App\Actions\EnsureIsAdminAction;
use App\DTOs\ReviewOrganizationPayoutAccountDTO;
use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Exceptions\PayoutException;
use App\Models\Organization;
use App\Models\OrganizationAdminEvent;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// SCRUM-544 (P8-4): a platform administrator approves or rejects (with a reason) an organisation's payout account,
// having compared Paystack's account name with the organisation's legal_name. Administrators review, never edit.
// Approval starts the wait before payouts may use it (usable_from). Locks the organisation's row first, then the
// account's, and re-reads both: only a PENDING_REVIEW account at the revision the administrator was shown can be
// decided, so an approval never lands on details an owner changed after the page was opened, and two administrators
// can't both decide it.
class ReviewOrganizationPayoutAccountAction extends Action
{
    public function execute(ReviewOrganizationPayoutAccountDTO $dto): OrganizationPayoutAccount
    {
        EnsureIsAdminAction::new()->execute($dto, 'You must be an administrator to review an organisation payout account.');

        if (is_null($dto->account)) {
            throw new PayoutException('Payout account not found.', 404);
        }

        $reason = filled($dto->reason) ? trim($dto->reason) : null;

        if (! $dto->approve && is_null($reason)) {
            throw new PayoutException('Please give a reason for rejecting this payout account.', 422);
        }

        return DB::transaction(function () use ($dto, $reason) {
            $organization = Organization::withTrashed()->whereKey($dto->account->organization_id)->lockForUpdate()->first();
            $account = OrganizationPayoutAccount::query()->whereKey($dto->account->id)->lockForUpdate()->first();

            if (is_null($organization) || is_null($account)) {
                throw new PayoutException('Payout account not found.', 404);
            }

            if (! $account->isPendingReview()) {
                throw new PayoutException('This payout account has already been reviewed.', 409);
            }

            if ($account->revision !== $dto->revision) {
                throw new PayoutException('This payout account was changed after you opened it. Reload the page and review it again.', 409);
            }

            // Separation of duties: nobody decides on their own organisation's account.
            if ($account->created_by_id === $dto->user->id || $organization->isAdministeredBy($dto->user)) {
                throw new PayoutException("You can't review the payout account of an organisation you help run.", 403);
            }

            if ($dto->approve && ! $organization->canTakeRevenueShare()) {
                throw new PayoutException('Only a verified provider organisation\'s payout account can be approved.', 422);
            }

            // Security review: an account submitted by someone who is no longer an owner (demoted, removed, deleted)
            // can only be rejected -- an owner has to submit it again.
            if ($dto->approve && ! self::submitterIsOwner($organization, $account)) {
                throw new PayoutException('This payout account was submitted by someone who is no longer an owner of the organisation, so it can only be rejected.', 422);
            }

            // SCRUM-553 (security review M1): not while an owner or admin's removal or demotion is recent, nor when one
            // happened after these details were submitted -- an owner must submit them again once the lock is over.
            if ($dto->approve && ($message = self::rosterRefusal($organization, $account))) {
                throw new PayoutException($message, 422);
            }

            $now = now();
            $account->fill([
                'status' => $dto->approve ? OrganizationPayoutAccountStatusEnum::approved->value : OrganizationPayoutAccountStatusEnum::rejected->value,
                'reviewed_by_id' => $dto->user->id,
                'reviewed_at' => $now,
                'rejection_reason' => $dto->approve ? null : $reason,
                // SCRUM-565: a simulated account is usable as soon as it is approved -- the wait lets the owners and
                // admins stop a hijacked account before real money reaches it, and none ever can reach a simulated one
                // (a real payout refuses it). Its review stays, so testers see that step.
                'usable_from' => $dto->approve ? ($account->is_simulated ? $now : OrganizationPayoutAccount::usableFromIfApprovedAt($now)) : null,
            ])->save();

            $event = $dto->approve ? OrganizationPayoutAccountEvent::APPROVED : OrganizationPayoutAccountEvent::REJECTED;
            OrganizationPayoutAccountEvent::record($account, $event, $dto->user, $reason, $organization->legal_name);
            NotifyOrganizationOfPayoutAccountEventAction::new()->execute($organization, $account, $event);

            return $account;
        });
    }

    public const ROSTER_CHANGED_SINCE_SUBMISSION = 'An owner or admin of this organisation was removed or demoted after this payout account was submitted, so it can only be rejected. An owner must submit it again.';

    // Why approval is refused because of the roster, or null.
    public static function rosterRefusal(Organization $organization, OrganizationPayoutAccount $account): ?string
    {
        if ($until = OrganizationAdminEvent::payoutAccountChangeBlockedUntil($organization->id)) {
            return 'An owner or admin of this organisation was removed or demoted recently, so its payout account can\'t be approved until '
                .EnsureCanSetOrganizationPayoutAccountAction::utcLabel($until).'.';
        }

        $submittedAt = OrganizationPayoutAccountEvent::query()
            ->where('organization_id', $organization->id)
            ->whereIn('action', [OrganizationPayoutAccountEvent::CREATED, OrganizationPayoutAccountEvent::CHANGED])
            ->max('created_at');

        $removedSince = OrganizationAdminEvent::query()
            ->where('organization_id', $organization->id)
            ->whereRemovalOrDemotion()
            ->when($submittedAt, fn ($query) => $query->where('created_at', '>=', $submittedAt))
            ->exists();

        return $submittedAt && $removedSince ? self::ROSTER_CHANGED_SINCE_SUBMISSION : null;
    }

    public static function submitterIsOwner(Organization $organization, OrganizationPayoutAccount $account): bool
    {
        $submitter = $account->created_by_id ? User::query()->find($account->created_by_id) : null;

        return $submitter !== null && $organization->isOwnedBy($submitter);
    }
}

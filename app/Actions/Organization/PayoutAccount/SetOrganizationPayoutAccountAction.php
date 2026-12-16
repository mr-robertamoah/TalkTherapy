<?php

namespace App\Actions\Organization\PayoutAccount;

use App\Actions\Action;
use App\Actions\Admin\NotifyUninvolvedAdminsAction;
use App\Actions\Payout\RegisterPaystackTransferRecipientAction;
use App\DTOs\OrganizationPayoutAccountDTO;
use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Exceptions\PayoutException;
use App\Models\Organization;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use App\Models\User;
use App\Notifications\OrganizationPayoutAccountAwaitingReviewNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

// SCRUM-544 (P8-4): an owner adds or changes their organisation's payout account. Paystack resolves the account (the
// holder's name comes back and is stored) and registers it as a Transfer Recipient (RegisterPaystackTransferRecipientAction,
// shared with counsellors) -- outside any transaction, so no lock is held over the network. Then, in one transaction:
// the organisation's row is locked FIRST (before any plain read, as EnsureCounsellorOfferCapAction explains), the
// owner/verified-provider check runs again (an owner demoted or an organisation unverified while Paystack answered is
// refused), and the one row is written back to PENDING_REVIEW with the last decision cleared, the revision bumped, an
// event recorded, and every owner and admin plus the platform administrators told.
// Security review: at most payments.organization_payout_account.submissions_per_hour submissions per organisation an
// hour (on top of the route's per-person throttle), and a re-submission while the account is still waiting for review
// doesn't tell the platform administrators again (it's already in their list).
class SetOrganizationPayoutAccountAction extends Action
{
    public const TOO_MANY = 'This organisation\'s payout account has been changed too many times in the last hour. Please try again later.';

    public static function limiterKey(int $organizationId): string
    {
        return 'organization-payout-account:'.$organizationId;
    }

    public function execute(OrganizationPayoutAccountDTO $dto): OrganizationPayoutAccount
    {
        EnsureCanSetOrganizationPayoutAccountAction::new()->execute($dto->user, $dto->organization);

        $key = self::limiterKey($dto->organization->id);
        if (RateLimiter::tooManyAttempts($key, (int) config('payments.organization_payout_account.submissions_per_hour'))) {
            throw new PayoutException(self::TOO_MANY, 429);
        }
        RateLimiter::hit($key, 3600);

        $registered = RegisterPaystackTransferRecipientAction::new()->execute($dto->user, $dto->type, $dto->accountNumber, $dto->bankCode, $dto->currency);

        return DB::transaction(function () use ($dto, $registered) {
            $organization = Organization::withTrashed()->whereKey($dto->organization->id)->lockForUpdate()->first();

            EnsureCanSetOrganizationPayoutAccountAction::new()->execute($dto->user, $organization);

            $account = OrganizationPayoutAccount::query()->where('organization_id', $organization->id)->first()
                ?? new OrganizationPayoutAccount(['organization_id' => $organization->id, 'revision' => 0]);
            $event = $account->exists ? OrganizationPayoutAccountEvent::CHANGED : OrganizationPayoutAccountEvent::CREATED;
            $alreadyAwaitingReview = $account->exists && $account->isPendingReview();

            $account->fill([
                'type' => $dto->type->value,
                'bank_code' => $dto->bankCode,
                'bank_name' => $registered['bankName'],
                'account_name' => $registered['accountName'],
                'masked_account_number' => $registered['maskedAccountNumber'],
                'recipient_code' => $registered['recipientCode'],
                'currency' => $dto->currency,
                // Trimmed by the request (TrimStrings); an empty one is null.
                'tax_identification_number' => filled($dto->taxIdentificationNumber) ? $dto->taxIdentificationNumber : null,
                'status' => OrganizationPayoutAccountStatusEnum::pendingReview->value,
                'revision' => $account->revision + 1,
                'created_by_id' => $dto->user->id,
                'reviewed_by_id' => null,
                'reviewed_at' => null,
                'rejection_reason' => null,
                'usable_from' => null,
            ])->save();

            OrganizationPayoutAccountEvent::record($account, $event, $dto->user, legalName: $organization->legal_name);
            NotifyOrganizationOfPayoutAccountEventAction::new()->execute($organization, $account, $event);

            if (! $alreadyAwaitingReview) {
                $this->notifyPlatformAdmins($organization, $account, $event);
            }

            return $account;
        });
    }

    // Every platform administrator who doesn't help run this organisation (they couldn't review it --
    // ReviewOrganizationPayoutAccountAction). Best effort: a failure here is reported, never thrown.
    private function notifyPlatformAdmins(Organization $organization, OrganizationPayoutAccount $account, string $event): void
    {
        $runsIt = $organization->admins()->pluck('users.id')->all();

        NotifyUninvolvedAdminsAction::new()->execute(
            fn (User $admin) => in_array($admin->id, $runsIt, true),
            new OrganizationPayoutAccountAwaitingReviewNotification($organization, $account, $event === OrganizationPayoutAccountEvent::CHANGED),
            about: 'an organisation payout account awaiting review',
        );
    }
}

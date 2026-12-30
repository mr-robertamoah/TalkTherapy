<?php

namespace App\Actions\Payout;

use App\Actions\Action;
use App\DTOs\PayoutDestinationDTO;
use App\Models\CounsellorPayoutAccount;
use App\Notifications\PayoutDestinationChangedNotification;

// TT-7.6a/SCRUM-225: verify-then-register, mirroring InitiatePaystackChargeAction's shape (one
// action owning both the Paystack call(s) and the resulting persistence) -- not split across
// several thinner actions, consistent with how this codebase already handles a single external
// charge-initiation call plus its DB write.
class CreateCounsellorPayoutDestinationAction extends Action
{
    public function execute(PayoutDestinationDTO $dto): CounsellorPayoutAccount
    {
        // Defense in depth (security review): this action's own safety must not depend entirely
        // on every future caller remembering to route through PayoutService::onboardDestination()
        // first -- re-running the same check here is cheap and makes this action safe even if a
        // later ticket (e.g. TT-7.6d's controller) ever calls it directly by mistake.
        EnsureCanOnboardPayoutDestinationAction::new()->execute($dto);

        $counsellor = $dto->user->counsellor;

        // SCRUM-544: the Paystack resolve + Transfer Recipient calls are shared with organisation payout accounts.
        $registered = RegisterPaystackTransferRecipientAction::new()->execute($dto->user, $dto->type, $dto->accountNumber, $dto->bankCode, $dto->currency);

        // A direct query, not $counsellor->payoutAccount -- a null-result relation is cached on
        // the model instance, so a caller who checks eligibility (EnsureCanOnboardPayoutDestinationAction,
        // which touches $dto->user->counsellor) and then calls this action using the SAME
        // in-memory $counsellor object across two separate onboarding calls (e.g. this exact
        // scenario is exercised in this file's own test suite) would otherwise see a stale
        // "no existing destination" even on a genuine replacement, silently skipping the
        // security-relevant destination-changed notification.
        $hadExistingDestination = CounsellorPayoutAccount::query()->where('counsellor_id', $counsellor->id)->exists();

        $payoutAccount = CounsellorPayoutAccount::query()->updateOrCreate(
            ['counsellor_id' => $counsellor->id],
            [
                'type' => $dto->type->value,
                'bank_code' => $dto->bankCode,
                'bank_name' => $registered['bankName'],
                'account_name' => $registered['accountName'],
                'masked_account_number' => $registered['maskedAccountNumber'],
                'recipient_code' => $registered['recipientCode'],
                // SCRUM-553: matched against organisation payout accounts in the admin review.
                'recipient_fingerprint' => $registered['recipientFingerprint'],
                'currency' => $dto->currency,
                // SCRUM-565: set on every write, from the same decision that chose the client -- the flag describes the
                // recipient just registered (security review L2: this row is an upsert).
                'is_simulated' => $registered['isSimulated'],
            ]
        );

        // Only on a genuine CHANGE, not first-time onboarding -- see the notification's own
        // comment for why (nothing suspicious about a first-time setup).
        if ($hadExistingDestination) {
            $counsellor->notify(new PayoutDestinationChangedNotification((bool) $payoutAccount->is_simulated));
        }

        return $payoutAccount;
    }
}

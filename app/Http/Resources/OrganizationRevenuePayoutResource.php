<?php

namespace App\Http\Resources;

use App\Actions\Organization\Payout\GetOrganizationPayoutHoldAction;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Jobs\ProcessOrganizationPayoutJob;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-546 (P8-6): an organisation payout on its revenue page, for its owners and admins -- its own reference, amount,
// status and dates, and, when it failed, why as a code the page words in plain language (failure()). Paystack's own
// text is never passed on (it isn't written for them, and the dashboard and notifications leave it out too); a
// "Not sent: ..." reason the platform wrote itself is mapped to its code. No account details, no shares, no payments.
class OrganizationRevenuePayoutResource extends JsonResource
{
    public const FAILURE_TRANSFER = 'transfer_failed';

    public const FAILURE_REFUNDED = 'refunded';

    public const FAILURE_ACCOUNT_CHANGED = 'account_changed';

    public const FAILURE_SWITCHED_OFF = 'switched_off';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'amount' => $this->amount,
            'currency' => $this->currency,
            // SCRUM-561: made while payments were simulated -- labelled wherever it is shown (SimulatedBadge).
            'isSimulated' => (bool) $this->is_simulated,
            'status' => $this->status,
            'failure' => $this->status === CounsellorPayoutStatusEnum::failed->value ? self::failure($this->failure_reason) : null,
            'createdAt' => $this->created_at,
            'updatedAt' => $this->updated_at,
        ];
    }

    // A failed payout's reason as a code: one of GetOrganizationPayoutHoldAction's holds, refunded, account_changed or
    // switched_off when the job refused to send it, else transfer_failed (Paystack's refusal, whatever it said).
    public static function failure(?string $reason): string
    {
        $known = [
            ProcessOrganizationPayoutJob::NOT_SENT_REFUNDED => self::FAILURE_REFUNDED,
            ProcessOrganizationPayoutJob::NOT_SENT_ACCOUNT_CHANGED => self::FAILURE_ACCOUNT_CHANGED,
            ProcessOrganizationPayoutJob::NOT_SENT_DISABLED => self::FAILURE_SWITCHED_OFF,
        ];

        foreach (GetOrganizationPayoutHoldAction::HOLDS as $hold) {
            $known[GetOrganizationPayoutHoldAction::failureReason($hold)] = $hold;
        }

        return $known[$reason ?? ''] ?? self::FAILURE_TRANSFER;
    }
}

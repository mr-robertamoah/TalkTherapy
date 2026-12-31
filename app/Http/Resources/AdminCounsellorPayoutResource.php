<?php

namespace App\Http\Resources;

use App\Enums\CounsellorPayoutStatusEnum;
use App\Support\AdminAuthority;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminCounsellorPayoutResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // SCRUM-589: a payout of a counsellor the viewing administrator is too close to (AdminAuthority::overCounsellor --
        // their own or a ward's counsellor profile, or one caring for them or a ward) shows only that it exists. Every
        // admin action on that counsellor is already refused.
        $viewer = $request->user();
        if ($viewer?->isAdmin() && ! AdminAuthority::overCounsellor($viewer, (int) $this->counsellor_id)) {
            return ['id' => $this->id, 'involved' => true];
        }

        // The most recent FAILED status-history row's message, if any -- the one place a failure
        // reason (e.g. "Paystack could not initiate this transfer.") is recorded
        // (RecordCounsellorPayoutStatusAction) -- never surfaced on the counsellor-facing
        // CounsellorPayoutResource (TT-7.6d), only here for admin audit purposes.
        $failureMessage = $this->statusHistories
            ->sortByDesc('id')
            ->firstWhere('status', CounsellorPayoutStatusEnum::failed->value)
            ?->message;

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'counsellorId' => $this->counsellor->id,
            'counsellorName' => $this->counsellor->getName(),
            'initiatedBy' => $this->initiated_by_id === $this->counsellor->user_id
                ? 'Self'
                : $this->initiatedBy?->name,
            'amount' => $this->amount,
            'currency' => $this->currency,
            // SCRUM-561: made while payments were simulated -- labelled wherever it is shown (SimulatedBadge).
            'isSimulated' => (bool) $this->is_simulated,
            'status' => $this->status,
            'failureMessage' => $failureMessage,
            'createdAt' => $this->created_at,
            'involved' => false,
        ];
    }
}

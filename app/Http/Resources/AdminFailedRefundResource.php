<?php

namespace App\Http\Resources;

use App\Support\GuardianPayment;
use App\Support\NarrowUserProjection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-387 (review): a refund the provider failed, on the admin refund requests page. Nothing
// retries one (RecordRefundStatusAction), so it is listed for an administrator to follow up by hand.
// The payer is name and username only, as on the requests above it (RequestResource).
class AdminFailedRefundResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // SCRUM-589: a refund the viewing administrator is involved in (Refund::involvesAdmin) shows only that it exists,
        // like a refund request in the queue (RefundRequestResource).
        $viewer = $request->user();
        if ($viewer?->isAdmin() && $this->resource->involvesAdmin($viewer)) {
            return ['id' => $this->id, 'involved' => true];
        }

        // Preloaded: the refund's failed status changes, latest first.
        $failure = $this->statusHistories->first();

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'amount' => $this->amount,
            'currency' => $this->currency,
            // SCRUM-561: made while payments were simulated -- labelled wherever it is shown (SimulatedBadge).
            'isSimulated' => (bool) $this->is_simulated,
            'from' => NarrowUserProjection::of($this->requestedBy),
            // SCRUM-621 (SCRUM-593): whose place it was, when a guardian paid for their ward's (the refund is the guardian's).
            'paidFor' => GuardianPayment::paidFor($this->transaction),
            'failureReason' => $failure?->message,
            'failedAt' => ($failure?->created_at ?? $this->updated_at)?->toIso8601String(),
            'involved' => false,
        ];
    }
}

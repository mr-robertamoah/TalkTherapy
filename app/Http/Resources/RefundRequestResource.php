<?php

namespace App\Http\Resources;

use App\Support\GuardianPayment;
use App\Support\NarrowUserProjection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// TT-7.7c/SCRUM-251: used both for the admin review queue's own listing and as
// GetRequestResourceAction's `RequestTypeEnum::refund` branch (the JSON returned from the shared
// accept/reject endpoint, RequestController::respond()) -- neither existing RequestResource nor
// OrganizationRequestResource fits, since a refund's `for` is a Transaction, not a
// Therapy/Organization/OrganizationCounsellor either of them already knows how to resolve.
class RefundRequestResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // SCRUM-587 (M3): a refund an administrator is involved in (their own, a ward's, or a payment for care they aren't
        // overseeing -- Request::involvesAdmin) shows them only that it exists: another administrator answers it.
        $viewer = $request->user();
        if ($viewer?->isAdmin() && $this->resource->involvesAdmin($viewer)) {
            return ['id' => $this->id, 'status' => $this->status, 'type' => $this->type, 'involved' => true];
        }

        $transaction = $this->for;

        return [
            'id' => $this->id,
            'status' => $this->status,
            'type' => $this->type,
            // SCRUM-387 (security review): every administrator reads this list -- name and
            // username only, never the payer's dob, gender or country.
            'from' => NarrowUserProjection::of($this->from),
            'reason' => $this->data['reason'] ?? null,
            'rejectionReason' => $this->data['rejectionReason'] ?? null,
            // SCRUM-513 (security review L2): why an administrator approved it -- an internal note, for administrators
            // only. Everything that returns this resource is admin-only today (the refund queue, and answering a refund),
            // but the gate keeps it so if that changes.
            'approvalReason' => $this->when($request->user()?->isAdmin() === true, fn () => $this->data['approvalReason'] ?? null),
            'transaction' => $transaction ? [
                'id' => $transaction->id,
                'reference' => $transaction->reference,
                'amount' => $transaction->amount,
                'currency' => $transaction->currency,
                // SCRUM-561: made while payments were simulated -- labelled wherever it is shown (SimulatedBadge).
                'isSimulated' => (bool) $transaction->is_simulated,
                // Best-effort context for the admin reviewing this -- never guaranteed to exist
                // (a refund-eligible transaction's `for` is always a Therapy or Session in
                // practice, but nothing here hard-requires it).
                'subjectName' => $transaction->for?->name ?? null,
                // SCRUM-621 (SCRUM-593): a guardian's payment for their ward's place -- `from` is the guardian who paid
                // (only the payer may ask), and this is whose place it was. Administrators only, name and username only.
                'paidFor' => GuardianPayment::paidFor($transaction),
            ] : null,
            'createdAt' => $this->created_at->diffForHumans(),
            // SCRUM-554: the moment, for the admin list's date filter (shown in UTC, the days it filters by).
            'requestedAt' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}

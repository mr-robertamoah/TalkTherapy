<?php

namespace App\Http\Resources;

use App\Enums\RequestStatusEnum;
use App\Models\Request as RequestModel;
use App\Support\NarrowUserProjection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-526: an organisation's admin page (GetOrganizationForAdminAction) -- platform administrators only. Its own
// details (an organisation's, not a person's: legal name, registration number, contact email and phone), the people
// who run it by name and username only (NarrowUserProjection), its verification requests and its billing standing.
// Listed fields only, never a spread of a model or of a request's `data`.
class AdminOrganizationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $requests = $this->sentRequests;
        $pending = $requests->firstWhere('status', RequestStatusEnum::pending->value);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'legalName' => $this->legal_name,
            'registrationNumber' => $this->registration_number,
            'description' => $this->description,
            'email' => $this->email,
            'phone' => $this->phone,
            'logo' => $this->logo?->url,
            'isProvider' => (bool) $this->is_provider,
            'isConsumer' => (bool) $this->is_consumer,
            'createdAt' => $this->created_at,
            'activeMembers' => (int) $this->active_members_count,
            'activeCounsellors' => (int) $this->active_counsellors_count,
            'admins' => $this->admins->map(fn ($admin) => [
                ...NarrowUserProjection::of($admin),
                'role' => $admin->pivot->role,
            ])->values(),
            'verification' => [
                'verifiedAt' => $this->verified_at,
                'pendingRequestId' => $pending?->id,
                // What the organisation submitted when it asked (the request's data), else what it holds now.
                'requests' => $requests->map(fn (RequestModel $verification) => [
                    'id' => $verification->id,
                    'status' => $verification->status,
                    'createdAt' => $verification->created_at,
                    'answeredAt' => $verification->status === RequestStatusEnum::pending->value ? null : $verification->updated_at,
                    'legalName' => $verification->data['legalName'] ?? null,
                    'registrationNumber' => $verification->data['registrationNumber'] ?? null,
                    'respondedBy' => $verification->respondedBy ? NarrowUserProjection::of($verification->respondedBy) : null,
                    'rejectionReason' => $verification->status === RequestStatusEnum::rejected->value ? ($verification->data['rejectionReason'] ?? null) : null,
                ])->values(),
            ],
            'billing' => [
                'suspendedAt' => $this->billing_suspended_at,
                'suspensionReason' => $this->billing_suspension_reason,
                'hasPaymentInstrument' => (bool) $this->paymentInstrument,
                'latestFailedInvoice' => $this->latestFailedInvoice ? [
                    'periodStart' => $this->latestFailedInvoice->period_start,
                    'periodEnd' => $this->latestFailedInvoice->period_end,
                    'amount' => $this->latestFailedInvoice->amount,
                    'currency' => $this->latestFailedInvoice->currency,
                ] : null,
                // The billing page, searched for this organisation (where a settlement is retried or a suspension lifted).
                'url' => route('administrator.organization_billing', ['search' => $this->name]),
            ],
        ];
    }
}

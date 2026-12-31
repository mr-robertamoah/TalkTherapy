<?php

namespace App\Http\Resources;

use App\Enums\RequestStatusEnum;
use App\Models\Counsellor;
use App\Models\License;
use App\Support\AdminAuthority;
use App\Support\CounsellorVerification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminCounsellorVerificationRequestResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Request::from() is a generic morphTo() shared across every RequestTypeEnum case, so
        // it isn't given withTrashed() globally (see SCRUM-61). `from` is expected to always be
        // a Counsellor for this request type, so resolve it directly with withTrashed() here
        // instead -- the counsellor who submitted this verification request may have since
        // deleted their account. Guarding on from_type first (rather than assuming) means a
        // request misrouted to this resource with a non-Counsellor `from` degrades to a null
        // counsellor instead of silently returning an unrelated Counsellor row that happens to
        // share the same numeric id.
        // SCRUM-555: as the admin list loaded it (GetVerificationRequestsForAdminAction), else read here.
        $counsellor = $this->from_type === Counsellor::class
            ? ($this->relationLoaded('from') ? $this->from : Counsellor::withTrashed()->find($this->from_id))
            : null;

        // SCRUM-587 (M3 review): a request from a counsellor caring for the viewer (or a ward) -- who it is and where it
        // stands, never their contact details, licences or document links: another administrator answers it.
        if ($counsellor !== null && AdminAuthority::involvedWithCounsellor($request->user(), $counsellor)) {
            return [
                'from' => $counsellor->getName(),
                'counsellor' => ['id' => $counsellor->id, 'name' => $counsellor->getName(), 'username' => $counsellor->user?->username],
                'viewerInvolved' => true,
                'id' => $this->id,
                'type' => $this->type,
                'status' => $this->status,
                'createdAt' => $this->created_at?->diffForHumans(),
            ];
        }

        return [
            'from' => $counsellor?->getName(),
            'counsellor' => [
                'id' => $counsellor?->id,
                'name' => $counsellor?->getName(),
                'username' => $counsellor?->user?->username,
                'profession' => $this->when($counsellor?->profession, new ProfessionResource($counsellor?->profession)),
                'phone' => $counsellor?->phone,
                'email' => $counsellor?->email,
                'avatar' => $counsellor?->avatar?->url,
                // SCRUM-31: where their verification stands now (a renewal, an ended one...).
                'verification' => $counsellor ? CounsellorVerification::projection($counsellor, $request->user()) : null,
            ],
            'viewerInvolved' => false,
            'id' => $this->id,
            'type' => $this->type,
            'status' => $this->status,
            // SCRUM-430 (QA): the admin list's "Sent" column.
            'createdAt' => $this->created_at?->diffForHumans(),
            // SCRUM-526: why it was rejected, as the administrator gave it (the counsellor is told it too).
            'rejectionReason' => $this->status === RequestStatusEnum::rejected->value ? ($this->data['rejectionReason'] ?? null) : null,
            'nationalIdLicense' => new LicenseResource($this->licence('nationalIdLicense')),
            'otherLicense' => new LicenseResource($this->licence('otherLicense')),
        ];
    }

    // A licence the request names: as the admin list loaded it for the page (SCRUM-555), else read here.
    private function licence(string $key): ?License
    {
        if ($this->resource->relationLoaded($key)) {
            return $this->resource->getRelation($key);
        }

        return License::find($this->data[$key] ?? null);
    }
}

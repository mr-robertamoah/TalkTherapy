<?php

namespace App\Http\Resources;

use App\Support\AdminAuthority;
use App\Support\CounsellorVerification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminCounsellorResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->getName(),
            'username' => $this->user->username,
            'profession' => $this->when($this->profession, new ProfessionResource($this->profession)),
            'phone' => $this->phone,
            'email' => $this->email,
            'avatar' => $this->avatar?->url,
            // SCRUM-31: the admin view of their verification.
            'verification' => CounsellorVerification::projection($this->resource, $request->user()),
            // SCRUM-576 (user decision A): the latest revocation (when, by whom, why) for a revoked counsellor, so a super
            // administrator sees it before lifting it with "Verify now" (the same as their verification history shows).
            'revocation' => $this->when(
                // SCRUM-587 (M3 review): not to an administrator this counsellor is caring for (as the verification itself).
                ! is_null($this->verification_revoked_at) && $request->user()?->isSuperAdmin() && ! AdminAuthority::involvedWithCounsellor($request->user(), $this->resource),
                fn () => $this->revocationProjection(),
            ),
            // SCRUM-587 (M3): a counsellor caring for the viewer (or a ward) -- the list offers no admin actions on them.
            'viewerInvolved' => AdminAuthority::involvedWithCounsellor($request->user(), $this->resource),
            // TODO add some stats
        ];
    }

    private function revocationProjection(): ?array
    {
        $revocation = $this->resource->latestRevocation();

        return $revocation ? [
            'at' => $revocation->created_at?->toJSON(),
            'by' => $revocation->actor ? ['name' => $revocation->actor->name, 'username' => $revocation->actor->username] : null,
            'reason' => $revocation->reason,
        ] : null;
    }
}

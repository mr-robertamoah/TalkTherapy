<?php

namespace App\Http\Resources;

use App\Actions\TwoFactor\ResetTwoFactorByAdminAction;
use App\Enums\AdministratorTypeEnum;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminUserResource extends JsonResource
{
    // SCRUM-430: whether the account is suspended -- null when not loaded. Security review: a suspension the viewer is
    // involved in doesn't count -- the suspensions list keeps who was suspended from them (AdminSuspensionResource).
    // SCRUM-555 (security review): suspended only by those reads as not suspended (false), never as null -- a missing
    // pill beside the others' "active" said exactly that (the product call: they can't act on it anyway). The users
    // list's "suspended" filter follows the same rule.
    private function accountSuspendedFor(?User $viewer): ?bool
    {
        if (! array_key_exists('account_suspended', $this->getAttributes())) {
            return null;
        }

        if (! $this->account_suspended) {
            return false;
        }

        if (! $viewer || ! $this->relationLoaded('suspensions')) {
            return null;
        }

        return $this->suspensions->contains(fn ($suspension) => ! $suspension->involves($viewer));
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'firstName' => $this->firstName,
            'lastName' => $this->lastName,
            'gender' => $this->gender,
            'country' => $this->country,
            'username' => $this->username,
            'otherNames' => $this->otherNames,
            'email' => $this->email,
            'emailVerified' => (bool) $this->email_verified_at,
            'dob' => $this->dob,
            'age' => $this->age,
            'createdAt' => $this->created_at,
            // SCRUM-366: links an administrator to their read log. Only when loaded (no query per row).
            'isAdmin' => $this->relationLoaded('administrator') ? (bool) $this->administrator : null,
            // SCRUM-430: one role (super admin, admin, counsellor or user) and whether the account is suspended -- only
            // when the list loaded them (UserService::getUsersForAdmin), never a query per row.
            'role' => $this->relationLoaded('administrator') && array_key_exists('counsellor_exists', $this->getAttributes()) ? match (true) {
                $this->administrator?->type === AdministratorTypeEnum::super->value => 'super admin',
                (bool) $this->administrator => 'admin',
                (bool) $this->counsellor_exists => 'counsellor',
                default => 'user',
            } : null,
            'accountSuspended' => $this->accountSuspendedFor($request->user()),
            // SCRUM-193: shown beside the username in the admin users list.
            'avatar' => $this->avatar?->url,
            // SCRUM-34c: whether they have two-factor sign-in on -- for a super administrator only (they can reset it).
            'twoFactorEnabled' => $request->user()?->isSuperAdmin() ? $this->hasTwoFactorEnabled() : null,
            // SCRUM-456: Google is the account's only way in (no password, no verified email) -- what the reset modal says a
            // reset (on the server) then means; null otherwise. Super administrators only. The wording lives on the action.
            'googleOnlyNotice' => $request->user()?->isSuperAdmin() && $this->signsInOnlyWithGoogle()
                ? ResetTwoFactorByAdminAction::GOOGLE_ONLY.' '.ResetTwoFactorByAdminAction::GOOGLE_ONLY_ON_SERVER
                : null,
            // SCRUM-427: a new address waiting for its owner to confirm it (super administrators only).
            'pendingEmail' => $request->user()?->isSuperAdmin() ? $this->pending_email : null,
            // SCRUM-433: the last verified address the account had, and when it was remembered (super administrators
            // only) -- what support goes on when "This wasn't me" couldn't put it back.
            'lastVerifiedEmail' => $request->user()?->isSuperAdmin() ? $this->last_verified_email : null,
            'lastVerifiedEmailAt' => $request->user()?->isSuperAdmin() ? $this->last_verified_email_at : null,
            // SCRUM-424: when a scheduled reset applies (super administrators only; loaded, never a query per row).
            // SCRUM-574: an account set up by a super administrator, still waiting for its owner to use the emailed invite
            // (no password, email not verified) -- the row offers "Resend invite" (super administrators only).
            'invitePending' => $request->user()?->isSuperAdmin() ? $this->awaitingInvite() : null,
            'twoFactorResetDueAt' => $request->user()?->isSuperAdmin() && $this->relationLoaded('pendingTwoFactorReset') ? $this->pendingTwoFactorReset?->due_at : null,
        ];
    }
}

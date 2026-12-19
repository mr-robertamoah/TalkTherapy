<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Enums\OrganizationAdminRoleEnum;
use App\Models\Organization;
use App\Models\OrganizationContactEmailEvent;
use App\Models\User;
use App\Notifications\OrganizationContactEmailChangedNotification;
use Illuminate\Support\Facades\Notification;

// SCRUM-553 (security review M3): any admin may still change the organisation's contact email, but never silently --
// the change is recorded (organization_contact_email_events, append-only) and told to the PREVIOUS address and every
// owner. For 30 days the previous address also keeps getting security notices (Organization::recentContactEmails()).
// Called by UpdateOrganizationAction inside its transaction, with the organisation's row locked; notices go after commit.
class RecordOrganizationContactEmailChangeAction extends Action
{
    public function execute(Organization $organization, ?User $actor, ?string $previous): void
    {
        OrganizationContactEmailEvent::query()->create([
            'organization_id' => $organization->id,
            'actor_id' => $actor?->id,
            'from_email' => $previous,
            'to_email' => $organization->email,
        ]);

        $notification = new OrganizationContactEmailChangedNotification($organization, $previous);
        $owners = $organization->admins()->wherePivot('role', OrganizationAdminRoleEnum::owner->value)->get();

        if ($owners->isNotEmpty()) {
            Notification::send($owners, $notification);
        }

        // Skipped only for an owner whose VERIFIED email it is (their notice includes mail) -- security re-check N1.
        $ownerEmails = NotifyOrganizationSecurityContactsAction::verifiedEmailsOf($owners);

        if (filled($previous) && ! in_array(strtolower(trim($previous)), $ownerEmails, true)) {
            Notification::route('mail', trim($previous))->notify($notification);
        }
    }
}

<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Actions\Organization\PayoutAccount\SendPayoutAccountBackForReviewAction;
use App\Models\Organization;
use App\Models\OrganizationAdminEvent;
use App\Models\OrganizationPayoutAccountEvent;
use App\Models\User;
use App\Notifications\OrganizationRosterChangedNotification;
use Illuminate\Support\Facades\Notification;

// SCRUM-553: the one place an owner/admin roster change is recorded (OrganizationAdminEvent) -- by creating an
// organisation, adding, removing or re-roling an admin, and an owner or admin deleting their own account. The caller's
// transaction must hold the organisation's row lock when the change is a removal or a demotion.
// A removal, or an owner's demotion (security review M1/M2), also:
// - sends an APPROVED or PENDING_REVIEW payout account back for review and records it (SendPayoutAccountBackForReviewAction):
//   someone who has just pushed the others out mustn't keep an account they set up shortly before -- and approval is
//   refused until it is submitted again after the 72-hour lock (ReviewOrganizationPayoutAccountAction);
// - tells the person affected, every remaining owner and admin, and every contact email of the last 30 days that payout
//   account changes are frozen until the lock ends, and how to reach support. Always sent, after commit.
class RecordOrganizationRosterChangeAction extends Action
{
    public function execute(Organization $organization, string $action, User $subject, ?User $actor, ?string $fromRole, ?string $toRole): OrganizationAdminEvent
    {
        $event = OrganizationAdminEvent::query()->create([
            'organization_id' => $organization->id,
            'action' => $action,
            'user_id' => $subject->id,
            'actor_id' => $actor?->id,
            'from_role' => $fromRole,
            'to_role' => $toRole,
        ]);

        if (! $event->isRemovalOrDemotion()) {
            return $event;
        }

        $result = SendPayoutAccountBackForReviewAction::new()->execute(
            $organization, $actor, OrganizationPayoutAccountEvent::ROSTER_CHANGED, self::describe($subject, $event),
            recordWithoutAccount: false,
        );

        $notification = new OrganizationRosterChangedNotification(
            $organization, $subject, $event, OrganizationAdminEvent::payoutAccountChangeBlockedUntil($organization->id), $result['sentBack'],
        );
        $recipients = $organization->admins()->get();

        if (! $subject->trashed() && ! $recipients->contains('id', $subject->id)) {
            $recipients->push($subject);
        }

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, $notification);
        }

        NotifyOrganizationSecurityContactsAction::new()->execute($organization, $notification, $recipients);

        return $event;
    }

    private static function describe(User $subject, OrganizationAdminEvent $event): string
    {
        return $event->action === OrganizationAdminEvent::REMOVED
            ? sprintf('%s (%s) was removed.', $subject->name, strtolower((string) $event->from_role))
            : sprintf('%s was changed from %s to %s.', $subject->name, strtolower((string) $event->from_role), strtolower((string) $event->to_role));
    }
}

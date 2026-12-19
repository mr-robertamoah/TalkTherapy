<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Actions\Organization\PayoutAccount\SendPayoutAccountBackForReviewAction;
use App\Models\Organization;
use App\Models\OrganizationPayoutAccountEvent;
use App\Models\User;
use App\Notifications\OrganizationIdentityChangedNotification;
use Illuminate\Support\Facades\Notification;

// SCRUM-553: after an owner changes the organisation's legal name or registration number (UpdateOrganizationAction,
// inside its transaction, with the organisation's row ALREADY LOCKED). The organisation is not re-verified; instead
// its payout account goes back to review and the change is recorded (SendPayoutAccountBackForReviewAction), and every
// owner and admin is told, plus every contact email the organisation has had in the last 30 days (including the one it
// had before this save -- UpdateOrganizationAction records a contact email change first).
// On an unverified organisation with no account to send back, nothing is recorded: its identity isn't settled yet.
class RecordOrganizationIdentityChangeAction extends Action
{
    /**
     * @param  array<int, string>  $changed  the identity columns that changed (EnsureCanChangeOrganizationIdentityAction)
     * @param  array{legal_name: ?string, registration_number: ?string}  $before  their values before the update
     */
    public function execute(Organization $organization, User $actor, array $changed, array $before): void
    {
        if ($changed === []) {
            return;
        }

        $result = SendPayoutAccountBackForReviewAction::new()->execute(
            $organization, $actor, OrganizationPayoutAccountEvent::IDENTITY_CHANGED, self::describe($organization, $changed, $before),
            recordWithoutAccount: $organization->isVerified(),
        );

        if (! $organization->isVerified() && ! $result['sentBack']) {
            return;
        }

        $notification = new OrganizationIdentityChangedNotification($organization, $changed, $before, $result['sentBack']);
        $recipients = $organization->admins()->get();

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, $notification);
        }

        NotifyOrganizationSecurityContactsAction::new()->execute($organization, $notification, $recipients);
    }

    // What changed, old and new, for the event's reason.
    public static function describe(Organization $organization, array $changed, array $before): string
    {
        $labels = ['legal_name' => 'Legal name', 'registration_number' => 'Registration number'];

        return collect($changed)
            ->map(fn (string $column) => sprintf('%s changed from "%s" to "%s".', $labels[$column] ?? $column, $before[$column] ?? '', $organization->{$column} ?? ''))
            ->implode(' ');
    }
}

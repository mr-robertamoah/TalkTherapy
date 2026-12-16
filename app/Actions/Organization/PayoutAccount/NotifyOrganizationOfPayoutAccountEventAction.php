<?php

namespace App\Actions\Organization\PayoutAccount;

use App\Actions\Action;
use App\Models\Organization;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use App\Notifications\OrganizationPayoutAccountChangedNotification;
use Illuminate\Support\Facades\Notification;

// SCRUM-544 (P8-4): every owner and admin of the organisation (`admins` holds both roles) hears of every payout
// account event -- created, changed, approved, rejected -- so a change nobody expected is noticed during the wait
// before it can be used. On created and changed, the organisation's own contact email (organizations.email) is
// emailed too (security review): if an owner's account is taken over and the admins removed, someone still hears of
// it. The notification is afterCommit(): safe to send from inside the caller's transaction.
class NotifyOrganizationOfPayoutAccountEventAction extends Action
{
    public function execute(Organization $organization, OrganizationPayoutAccount $account, string $event): void
    {
        $notification = new OrganizationPayoutAccountChangedNotification($organization, $account, $event);
        $recipients = $organization->admins()->get();

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, $notification);
        }

        if (filled($organization->email) && in_array($event, [OrganizationPayoutAccountEvent::CREATED, OrganizationPayoutAccountEvent::CHANGED], true)) {
            Notification::route('mail', $organization->email)->notify($notification);
        }
    }
}

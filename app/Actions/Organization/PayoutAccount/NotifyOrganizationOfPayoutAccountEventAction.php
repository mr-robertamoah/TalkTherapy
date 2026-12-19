<?php

namespace App\Actions\Organization\PayoutAccount;

use App\Actions\Action;
use App\Actions\Organization\NotifyOrganizationSecurityContactsAction;
use App\Models\Organization;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use App\Notifications\OrganizationPayoutAccountChangedForFormerContactNotification;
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

        // SCRUM-553 (M3): every contact email of the last 30 days, not just the current one.
        if (in_array($event, [OrganizationPayoutAccountEvent::CREATED, OrganizationPayoutAccountEvent::CHANGED], true)) {
            // N3: a former contact address only hears that it changed -- no account details.
            NotifyOrganizationSecurityContactsAction::new()->execute($organization, $notification, $recipients, new OrganizationPayoutAccountChangedForFormerContactNotification($organization));
        }
    }
}

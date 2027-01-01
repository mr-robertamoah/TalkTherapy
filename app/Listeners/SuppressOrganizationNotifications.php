<?php

namespace App\Listeners;

use App\Support\OrganizationsFeature;
use Illuminate\Notifications\Events\NotificationSending;

// SCRUM-600: while organisations are switched off (ORGANIZATIONS_ENABLED), no organisation notification is sent on any
// channel -- one check for every one of them (OrganizationsFeature::NOTIFICATIONS), wherever it is sent from (an
// account closing, a refund, a queued job that was already waiting). Returns false to stop it, null otherwise.
class SuppressOrganizationNotifications
{
    public function handle(NotificationSending $event): ?bool
    {
        if (OrganizationsFeature::enabled() || ! in_array($event->notification::class, OrganizationsFeature::NOTIFICATIONS, true)) {
            return null;
        }

        return false;
    }
}

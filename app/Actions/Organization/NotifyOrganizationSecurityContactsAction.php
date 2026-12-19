<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Notification;

// SCRUM-553 (security review M3): emails a security notice (identity change, payout account added or changed, an owner
// or admin removed or demoted) to every contact email the organisation has had in the last 30 days
// (Organization::recentContactEmails()). An address is skipped only when it is the VERIFIED email of someone already
// told by account (they got the mail too) -- never because an unverified account claims it (security re-check N1:
// their notification is in-app only, so claiming the address would silence it). Addresses other than the current one
// get $forPreviousAddresses instead when given (N3: a short notice without account details). Each notification must
// accept an address (AnonymousNotifiable -> mail).
class NotifyOrganizationSecurityContactsAction extends Action
{
    /**
     * @param  iterable<User>  $alreadyTold
     */
    public function execute(Organization $organization, BaseNotification $notification, iterable $alreadyTold = [], ?BaseNotification $forPreviousAddresses = null): void
    {
        $toldByMail = self::verifiedEmailsOf($alreadyTold);
        $current = strtolower(trim((string) $organization->email));

        collect($organization->recentContactEmails())
            ->reject(fn (string $email) => in_array(strtolower($email), $toldByMail, true))
            ->each(fn (string $email) => Notification::route('mail', $email)->notify(
                strtolower($email) === $current || is_null($forPreviousAddresses) ? $notification : $forPreviousAddresses,
            ));
    }

    // The emails of these people that their own notification reaches by mail (verified), lowercased.
    /**
     * @param  iterable<User>  $users
     * @return array<int, string>
     */
    public static function verifiedEmailsOf(iterable $users): array
    {
        return collect($users)
            ->filter(fn (User $user) => filled($user->email) && $user->email_verified_at)
            ->map(fn (User $user) => strtolower(trim($user->email)))
            ->values()
            ->all();
    }
}

<?php

namespace App\Notifications;

use App\Models\Organization;
use App\Support\SupportEmail;
use App\Support\SupportPage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-553 (security re-check N3): to an organisation's FORMER contact email (changed in the last 30 days) when its payout
// account is added or changed -- only that it happened, never the account's details (bank, masked number, status), which
// the current address, owners and admins get (OrganizationPayoutAccountChangedNotification). Mail only.
class OrganizationPayoutAccountChangedForFormerContactNotification extends Notification implements ShouldQueue
{
    use Queueable;

    private int $organizationId;

    private ?string $organizationName;

    public function __construct(Organization $organization)
    {
        $this->organizationId = $organization->id;
        $this->organizationName = $organization->name;
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $organization = $this->organizationName ?? 'An organisation';

        return (new MailMessage)
            ->subject('An organisation payout account was changed')
            ->greeting('Hello!')
            ->line("The payout account of {$organization} was added or changed. You get this because this address was its contact email until recently.")
            ->line('Check the organisation dashboard. If you did not expect this, contact TalkTherapy support straight away at '.SupportEmail::address().'.')
            ->line(SupportPage::mailLine())
            ->action('Open the organisation dashboard', route('organizations.dashboard', ['organizationId' => $this->organizationId]));
    }
}

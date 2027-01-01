<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Support\Money;
use App\Support\NotificationEntry;
use App\Support\RevenueShare;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-146/148 (TT-6.4c): sent to the recipient (`to`) of a new compensation-change proposal or
// counter-offer -- a Counsellor on the org's turn, or (SCRUM-148) each admin of the Organization
// on the counsellor's turn. `$organization` is always the Organization the affiliation belongs
// to, regardless of which party actually proposed this specific round.
class OrganizationCounsellorCompensationChangeProposedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private Organization $organization, private array $terms)
    {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $via = ['database'];

        if ($notifiable->email_verified_at) {
            $via[] = 'mail';
        }

        return $via;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('New Compensation Terms Proposed')
            ->greeting("Hello {$this->notifiableName($notifiable)}!")
            ->line("New compensation terms have been proposed for your affiliation with {$this->organization->name}.")
            ->line($this->describeTerms())
            // SCRUM-541 (P8-1): the organisation's share of the counsellor's personal earnings, when the terms carry one.
            ->lineIf(! empty($this->terms['revenueShareBps']), __('organizations.revenue_share.mail.proposed', [
                'percentage' => RevenueShare::percent((int) ($this->terms['revenueShareBps'] ?? 0)),
            ]))
            ->line('Your current terms, if any, remain unchanged until you respond.')
            ->action('Go Home', url(''))
            ->line("Thank you for choosing to 'TalkTherapy'.");
    }

    // SCRUM-148: notifiable is a Counsellor on the org's turn, or a User (an org admin) on the
    // counsellor's counter-offer turn -- these expose the display name differently.
    private function notifiableName(object $notifiable): string
    {
        return $notifiable instanceof Counsellor ? $notifiable->getName() : $notifiable->name;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'organizationId' => $this->organization->id,
        ];
    }

    private function describeTerms(): string
    {
        return match ($this->terms['type'] ?? null) {
            OrganizationCounsellorCompensationTypeEnum::fixed->value => 'Proposed terms: '.Money::formatMajor($this->terms['amount'], $this->terms['currency']).'.',
            OrganizationCounsellorCompensationTypeEnum::percentage->value => "Proposed terms: {$this->terms['percentage']}% ({$this->terms['basis']}).",
            OrganizationCounsellorCompensationTypeEnum::free->value => 'Proposed terms: free (no compensation).',
            default => 'Proposed terms are available in the app.',
        };
    }

    // SCRUM-39 (TT-5.4b): in the notification center -- from the saved ids only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        return new NotificationEntry('New compensation terms were proposed', 'Your current terms, if any, stay until you respond.', NotificationEntry::link('organizations.mine.dashboard', []));
    }
}

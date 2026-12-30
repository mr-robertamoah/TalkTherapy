<?php

namespace App\Notifications;

use App\Contracts\SentOnlyToAdministrators;
use App\Contracts\ShownInNotificationCenter;
use App\Models\Organization;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use App\Support\NotificationEntry;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-544 (P8-4): to the platform administrators (each one who doesn't help run the organisation) when an
// organisation's payout account is added or changed -- or (SCRUM-553) sent back because its legal name or registration
// number changed -- and waits for review on the admin payouts page. Snapshotted when
// sent; the masked number and bank only -- never the full account number or the tax identification number.
class OrganizationPayoutAccountAwaitingReviewNotification extends Notification implements SentOnlyToAdministrators, ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    private int $organizationId;

    private ?string $organizationName;

    private ?string $maskedAccountNumber;

    private ?string $bankName;

    // SCRUM-569 (SCRUM-561 M7): an account added while payments were simulated -- its email carries the shared label.
    private bool $simulated = false;

    // SCRUM-553: $sentBackBecause -- an OrganizationPayoutAccountEvent action (IDENTITY_CHANGED, ROSTER_CHANGED) when it
    // went back to review without an owner changing it.
    public function __construct(Organization $organization, OrganizationPayoutAccount $account, private bool $changed, private ?string $sentBackBecause = null)
    {
        $this->organizationId = $organization->id;
        $this->organizationName = $organization->name;
        $this->maskedAccountNumber = $account->masked_account_number;
        $this->bankName = $account->bank_name;
        $this->simulated = (bool) $account->is_simulated;
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable->email_verified_at ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return SimulatedPayments::labelMail((new MailMessage)
            ->subject('An organisation payout account needs review')
            ->greeting("Hello {$notifiable->name},")
            ->line(self::message($this->toArray($notifiable)))
            ->line("Check that the account name matches the organisation's legal name before approving it.")
            ->action('Review payout accounts', route('administrator.payouts')), $this->simulated);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'organizationId' => $this->organizationId,
            'organizationName' => $this->organizationName,
            'changed' => $this->changed,
            'sentBackBecause' => $this->sentBackBecause,
            'maskedAccountNumber' => $this->maskedAccountNumber,
            'bankName' => $this->bankName,
        ];
    }

    // In the notification center.
    public static function present(array $data): NotificationEntry
    {
        return new NotificationEntry('An organisation payout account needs review', self::message($data), NotificationEntry::link('administrator.payouts', []));
    }

    private static function message(array $data): string
    {
        $organization = NotificationEntry::text($data, 'organizationName', 'An organisation');
        $account = collect([$data['maskedAccountNumber'] ?? null, $data['bankName'] ?? null])
            ->filter(fn ($part) => is_string($part) && $part !== '')
            ->implode(', ');
        $account = $account !== '' ? " ({$account})" : '';

        if (($data['sentBackBecause'] ?? null) === OrganizationPayoutAccountEvent::IDENTITY_CHANGED) {
            return "{$organization} changed its legal name or registration number, so its payout account{$account} waits for review again.";
        }

        if (($data['sentBackBecause'] ?? null) === OrganizationPayoutAccountEvent::ROSTER_CHANGED) {
            return "An owner or admin of {$organization} was removed or demoted, so its payout account{$account} waits for review again.";
        }

        return ($data['changed'] ?? false)
            ? "{$organization} changed its payout account{$account}. It waits for review."
            : "{$organization} added a payout account{$account}. It waits for review.";
    }
}

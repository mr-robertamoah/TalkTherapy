<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Organization;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use App\Support\NotificationEntry;
use App\Support\SimulatedPayments;
use App\Support\SupportPage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-544 (P8-4): to every owner and admin of a provider organisation on each payout account event -- created,
// changed, approved, rejected (NotifyOrganizationOfPayoutAccountEventAction). Always sent (like
// PayoutDestinationChangedNotification): where the organisation's money goes is a security matter, so a change nobody
// expected must reach them. On created/changed, the organisation's contact email gets the same email. What it says is snapshotted when sent, so a later change can't alter it: the masked number,
// the bank, the status, the rejection reason and when an approved account can be used. Never the full account number
// (never stored) or the tax identification number.
class OrganizationPayoutAccountChangedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    private int $organizationId;

    private ?string $organizationName;

    private ?string $maskedAccountNumber;

    private ?string $bankName;

    private string $status;

    private ?string $reason;

    private ?string $usableFrom;

    // SCRUM-569 (SCRUM-561 M7): an account added while payments were simulated -- its email carries the shared label.
    private bool $simulated = false;

    public function __construct(Organization $organization, OrganizationPayoutAccount $account, private string $event)
    {
        $this->organizationId = $organization->id;
        $this->organizationName = $organization->name;
        $this->maskedAccountNumber = $account->masked_account_number;
        $this->bankName = $account->bank_name;
        $this->status = $account->status;
        $this->reason = $event === OrganizationPayoutAccountEvent::REJECTED ? $account->rejection_reason : null;
        $this->usableFrom = $account->usable_from?->toJSON();
        $this->simulated = (bool) $account->is_simulated;
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // The organisation's contact email (NotifyOrganizationOfPayoutAccountEventAction): an address, not an account.
        if ($notifiable instanceof AnonymousNotifiable) {
            return ['mail'];
        }

        $via = ['database'];

        if ($notifiable->email_verified_at) {
            $via[] = 'mail';
        }

        return $via;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $organization = $this->organizationName ?? 'your organisation';
        $account = self::accountLine(['maskedAccountNumber' => $this->maskedAccountNumber, 'bankName' => $this->bankName]);

        $mail = (new MailMessage)
            ->subject(self::title($this->event))
            ->greeting($notifiable instanceof AnonymousNotifiable ? 'Hello!' : "Hello {$notifiable->name}!");

        $mail = match ($this->event) {
            OrganizationPayoutAccountEvent::CREATED => $mail->line("A payout account ({$account}) was added for {$organization}. The TalkTherapy team will check it before any payout is sent to it."),
            OrganizationPayoutAccountEvent::CHANGED => $mail->line("The payout account for {$organization} was changed to {$account}. The TalkTherapy team will check it before any payout is sent to it."),
            OrganizationPayoutAccountEvent::APPROVED => $mail->line("The payout account for {$organization} ({$account}) was approved.")
                ->line(($date = NotificationEntry::date($this->usableFrom)) ? "Payouts can be sent to it from {$date}." : 'Payouts can be sent to it after a short wait.'),
            default => $mail->error()->line("The payout account for {$organization} ({$account}) was not approved.")
                ->line('Reason: '.($this->reason ?? 'none given')),
        };

        if (in_array($this->event, [OrganizationPayoutAccountEvent::CREATED, OrganizationPayoutAccountEvent::CHANGED], true)) {
            $mail->line('If you did not expect this change, contact TalkTherapy support straight away.')
                ->line(SupportPage::mailLine());
        }

        // SCRUM-569 (security review): an added or changed account is a takeover-style alert -- its warning stays first,
        // and a simulated account's label comes after it saying the change is real (labelMail's security notice).
        $securityAlert = in_array($this->event, [OrganizationPayoutAccountEvent::CREATED, OrganizationPayoutAccountEvent::CHANGED], true);
        SimulatedPayments::labelMail($mail, $this->simulated, securityNotice: $securityAlert);

        return $mail
            ->action('Open the organisation dashboard', route('organizations.dashboard', ['organizationId' => $this->organizationId]))
            ->line("Thank you for choosing to 'TalkTherapy'.");
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'organizationId' => $this->organizationId,
            'organizationName' => $this->organizationName,
            'event' => $this->event,
            'maskedAccountNumber' => $this->maskedAccountNumber,
            'bankName' => $this->bankName,
            'status' => $this->status,
            'reason' => $this->reason,
            'usableFrom' => $this->usableFrom,
        ];
    }

    // In the notification center -- from the saved data only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        $event = $data['event'] ?? null;
        $organization = NotificationEntry::text($data, 'organizationName', 'your organisation');
        $account = self::accountLine($data);

        $message = match ($event) {
            OrganizationPayoutAccountEvent::CREATED => "A payout account ({$account}) was added for {$organization}. It will be checked before any payout is sent to it.",
            OrganizationPayoutAccountEvent::CHANGED => "The payout account for {$organization} was changed to {$account}. It will be checked before any payout is sent to it.",
            OrganizationPayoutAccountEvent::APPROVED => "The payout account for {$organization} ({$account}) was approved."
                .(($date = NotificationEntry::date($data['usableFrom'] ?? null)) ? " Payouts can be sent to it from {$date}." : ''),
            OrganizationPayoutAccountEvent::REJECTED => "The payout account for {$organization} ({$account}) was not approved: ".NotificationEntry::text($data, 'reason', 'no reason given'),
            default => "The payout account for {$organization} was updated.",
        };

        return new NotificationEntry(
            self::title($event),
            $message,
            NotificationEntry::link('organizations.dashboard', ['organizationId' => $data['organizationId'] ?? null]),
        );
    }

    private static function title(?string $event): string
    {
        return match ($event) {
            OrganizationPayoutAccountEvent::CREATED => 'An organisation payout account was added',
            OrganizationPayoutAccountEvent::CHANGED => 'An organisation payout account was changed',
            OrganizationPayoutAccountEvent::APPROVED => 'An organisation payout account was approved',
            OrganizationPayoutAccountEvent::REJECTED => 'An organisation payout account was not approved',
            default => 'An organisation payout account was updated',
        };
    }

    private static function accountLine(array $data): string
    {
        return collect([$data['maskedAccountNumber'] ?? null, $data['bankName'] ?? null])
            ->filter(fn ($part) => is_string($part) && $part !== '')
            ->implode(', ') ?: 'account';
    }
}

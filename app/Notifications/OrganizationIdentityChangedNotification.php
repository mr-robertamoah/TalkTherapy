<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Organization;
use App\Support\NotificationEntry;
use App\Support\SupportPage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-553: to every owner and admin of an organisation, and its contact email (before and after the change), when an
// owner changes its legal name or registration number (RecordOrganizationIdentityChangeAction). Always sent (like
// OrganizationPayoutAccountChangedNotification): the legal name is what its payout account is checked against, so a
// change nobody expected must reach them. Says whether the payout account went back for review. Snapshotted when sent.
class OrganizationIdentityChangedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    private const TITLE = "An organisation's legal details were changed";

    private int $organizationId;

    private ?string $organizationName;

    private ?string $legalNameFrom;

    private ?string $legalNameTo;

    private ?string $registrationNumberFrom;

    private ?string $registrationNumberTo;

    /**
     * @param  array<int, string>  $changed  the identity columns that changed
     * @param  array{legal_name: ?string, registration_number: ?string}  $before
     */
    public function __construct(Organization $organization, array $changed, array $before, private bool $payoutAccountSentForReview)
    {
        $this->organizationId = $organization->id;
        $this->organizationName = $organization->name;
        $legalNameChanged = in_array('legal_name', $changed, true);
        $registrationNumberChanged = in_array('registration_number', $changed, true);
        $this->legalNameFrom = $legalNameChanged ? ($before['legal_name'] ?? null) : null;
        $this->legalNameTo = $legalNameChanged ? $organization->legal_name : null;
        $this->registrationNumberFrom = $registrationNumberChanged ? ($before['registration_number'] ?? null) : null;
        $this->registrationNumberTo = $registrationNumberChanged ? $organization->registration_number : null;
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // The organisation's contact email: an address, not an account.
        if ($notifiable instanceof AnonymousNotifiable) {
            return ['mail'];
        }

        return $notifiable->email_verified_at ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $data = $this->toArray($notifiable);

        $mail = (new MailMessage)
            ->subject(self::TITLE)
            ->greeting($notifiable instanceof AnonymousNotifiable ? 'Hello!' : "Hello {$notifiable->name}!");

        foreach (self::changeLines($data) as $line) {
            $mail->line($line);
        }

        if ($this->payoutAccountSentForReview) {
            $mail->line('Its payout account has gone back to the TalkTherapy team for review. No payout is sent until it is approved again.');
        }

        return $mail
            ->line('If you did not expect this change, contact TalkTherapy support straight away.')
            ->line(SupportPage::mailLine())
            ->action('Open the organisation dashboard', route('organizations.dashboard', ['organizationId' => $this->organizationId]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'organizationId' => $this->organizationId,
            'organizationName' => $this->organizationName,
            'legalNameFrom' => $this->legalNameFrom,
            'legalNameTo' => $this->legalNameTo,
            'registrationNumberFrom' => $this->registrationNumberFrom,
            'registrationNumberTo' => $this->registrationNumberTo,
            'payoutAccountSentForReview' => $this->payoutAccountSentForReview,
        ];
    }

    // In the notification center -- from the saved data only.
    public static function present(array $data): NotificationEntry
    {
        $message = implode(' ', self::changeLines($data));

        if ($data['payoutAccountSentForReview'] ?? false) {
            $message .= ' Its payout account is being reviewed again; payouts wait until it is approved.';
        }

        return new NotificationEntry(
            self::TITLE,
            trim($message),
            NotificationEntry::link('organizations.dashboard', ['organizationId' => $data['organizationId'] ?? null]),
        );
    }

    /**
     * @return array<int, string>
     */
    private static function changeLines(array $data): array
    {
        $organization = NotificationEntry::text($data, 'organizationName', 'your organisation');
        $lines = [];

        if (filled($data['legalNameTo'] ?? null) || filled($data['legalNameFrom'] ?? null)) {
            $lines[] = sprintf('An owner changed the legal name of %s from "%s" to "%s".', $organization, NotificationEntry::text($data, 'legalNameFrom', 'none'), NotificationEntry::text($data, 'legalNameTo', 'none'));
        }

        if (filled($data['registrationNumberTo'] ?? null) || filled($data['registrationNumberFrom'] ?? null)) {
            $lines[] = sprintf('An owner changed the registration number of %s from "%s" to "%s".', $organization, NotificationEntry::text($data, 'registrationNumberFrom', 'none'), NotificationEntry::text($data, 'registrationNumberTo', 'none'));
        }

        return $lines ?: ["An owner changed the legal details of {$organization}."];
    }
}

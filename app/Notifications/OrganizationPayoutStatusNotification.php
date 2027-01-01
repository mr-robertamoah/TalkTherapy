<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Models\OrganizationPayout;
use App\Support\Money;
use App\Support\NotificationEntry;
use App\Support\OrganizationsFeature;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-545 (P8-5): to every owner and admin of a provider organisation when one of its payouts succeeds or fails
// (RecordOrganizationPayoutStatusAction, once per payout). Database, plus mail when the email is verified. Always sent
// (money leaving, or not leaving, the platform for the organisation -- like PayoutFailedNotification).
// Says only the amount, the currency, the status and the date (snapshotted when sent) -- never a client, a therapy, a
// counsellor, the payout's reference or Paystack's reason.
class OrganizationPayoutStatusNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    private int $organizationId;

    private ?string $organizationName;

    private int $amount;

    private string $currency;

    private string $status;

    private ?string $date;

    private bool $simulated;

    public function __construct(OrganizationPayout $payout)
    {
        $this->organizationId = $payout->organization_id;
        $this->organizationName = $payout->organization?->name;
        $this->amount = (int) $payout->amount;
        $this->currency = (string) $payout->currency;
        $this->status = (string) $payout->status;
        $this->date = $payout->created_at?->toJSON();
        $this->simulated = (bool) $payout->is_simulated;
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
        $entry = self::present($this->toArray($notifiable));

        // SCRUM-569 (QA): a simulated payout's subject leaves "simulated" to the label's "[Simulated] " prefix, so it isn't
        // said twice ("[Simulated] Organisation payout: not sent"); the notification centre keeps its own title.
        $succeeded = $this->status === CounsellorPayoutStatusEnum::succeeded->value;
        $subject = $this->simulated ? ($succeeded ? 'Organisation payout: not sent' : 'An organisation payout failed') : $entry->title;

        $mail = (new MailMessage)
            ->subject($subject)
            ->greeting("Hello {$notifiable->name}!");

        if (! $succeeded) {
            $mail->error();
        }

        $mail->line($entry->message);

        // SCRUM-600: still sent while organisations are switched off (money already moved), but the dashboard is a 404
        // then -- no button.
        if (OrganizationsFeature::enabled()) {
            $mail->action('Open the organisation dashboard', route('organizations.dashboard', ['organizationId' => $this->organizationId]));
        }

        // SCRUM-569 (SCRUM-561 M7): a simulated payout's email carries the shared label too.
        return SimulatedPayments::labelMail($mail->line("Thank you for choosing to 'TalkTherapy'."), $this->simulated);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'organizationId' => $this->organizationId,
            'organizationName' => $this->organizationName,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'date' => $this->date,
            'simulated' => $this->simulated,
        ];
    }

    // In the notification center -- from the saved data only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        $organization = NotificationEntry::text($data, 'organizationName', 'your organisation');
        $amount = is_int($data['amount'] ?? null) && is_string($data['currency'] ?? null)
            ? Money::format($data['amount'], $data['currency'])
            : 'a payout';
        $date = NotificationEntry::date($data['date'] ?? null);
        $started = $date ? " started on {$date}" : '';
        $succeeded = ($data['status'] ?? null) === CounsellorPayoutStatusEnum::succeeded->value;
        // SCRUM-600: no link while organisations are switched off (the dashboard is a 404 then).
        $link = OrganizationsFeature::enabled() ? NotificationEntry::link('organizations.dashboard', ['organizationId' => $data['organizationId'] ?? null]) : null;

        // SCRUM-565 (SCRUM-561 M3): a simulated payout is never sent -- it must never read as money that arrived.
        if (($data['simulated'] ?? false) === true) {
            return new NotificationEntry(
                $succeeded ? 'Simulated organisation payout: not sent' : 'A simulated organisation payout failed',
                $succeeded
                    ? "Payments are simulated on this server, so the payout of {$amount} for {$organization}{$started} went through its steps but was not sent. No real money moved."
                    : "Payments are simulated on this server, so the payout of {$amount} for {$organization}{$started} was never going to be sent, and it stopped before its last step. No real money moved.",
                $link,
            );
        }

        return new NotificationEntry(
            $succeeded ? 'An organisation payout was sent' : 'An organisation payout failed',
            $succeeded
                ? "The payout of {$amount} for {$organization}{$started} was sent to its payout account."
                : "The payout of {$amount} for {$organization}{$started} could not be sent. The money is back in the organisation's available balance, except any share of a payment that was refunded meanwhile.",
            $link,
        );
    }
}

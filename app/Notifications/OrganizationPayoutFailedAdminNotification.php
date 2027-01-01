<?php

namespace App\Notifications;

use App\Models\OrganizationPayout;
use App\Support\Money;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

// SCRUM-553: emailed to two platform administrators when an organisation payout fails after it was sent to Paystack (or
// may have been) -- RecordOrganizationPayoutStatusAction, matching PayoutFailedNotification for counsellors. Mail only.
// Says what came back to the organisation's balance and what was reversed (refunded payments), whether its owners and
// admins were told, and what an administrator can do. Snapshotted when sent; never an account number (the masked one
// isn't needed: administrators act from the payouts page).
class OrganizationPayoutFailedAdminNotification extends Notification implements ShouldQueue
{
    use Queueable;

    private ?string $organizationName;

    private string $amount;

    private string $reference;

    private ?string $reason;

    private string $returned;

    private string $reversed;

    // SCRUM-569 (M7): whether the payout was simulated. RecordOrganizationPayoutStatusAction tells no administrator of
    // a failed simulated payout (SCRUM-567); if one is ever sent, it carries the shared label.
    private bool $simulated = false;

    public function __construct(OrganizationPayout $payout, int $returnedAmount, int $reversedAmount, private bool $organizationTold)
    {
        $this->simulated = (bool) $payout->is_simulated;
        $this->organizationName = $payout->organization?->name;
        $this->amount = self::money($payout->currency, (int) $payout->amount);
        $this->reference = $payout->reference;
        $this->reason = self::cleanReason($payout->failure_reason);
        $this->returned = self::money($payout->currency, $returnedAmount);
        $this->reversed = $reversedAmount > 0 ? self::money($payout->currency, $reversedAmount) : '';
        $this->afterCommit();
    }

    public const REASON_MAX = 200;

    // Paystack's (or the job's) reason, as text an email can safely carry: control characters dropped, whitespace
    // collapsed, at most 200 characters (security review L4).
    public static function cleanReason(?string $reason): ?string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string) $reason) ?? '') ?? '');

        return $clean === '' ? null : Str::limit($clean, self::REASON_MAX);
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

        $mail = (new MailMessage)
            ->error()
            ->subject('An organisation payout failed')
            ->greeting("Hello {$notifiable->name},")
            ->line("A payout of {$this->amount} to {$organization} failed (reference {$this->reference}).")
            ->line('Reason: '.($this->reason ?: 'none given'))
            ->line("{$this->returned} went back to the organisation's balance, ready for a new payout.");

        if ($this->reversed !== '') {
            $mail->line("{$this->reversed} was reversed instead, because those payments had been refunded.");
        }

        return SimulatedPayments::labelMail($mail
            ->line($this->organizationTold
                ? "The organisation's owners and admins have been told."
                : 'The organisation has no owners or admins to tell, so nobody there knows yet.')
            ->line('What you can do:')
            ->line('- If the reason looks temporary (Paystack or balance trouble), start the payout again for the organisation from the Organisation payouts tab, or an owner can start it again from their dashboard.')
            ->line("- If the reason is the account itself (closed, invalid, or the name doesn't match), you can't change the organisation's bank details. Reject its payout account on the Payout accounts tab with a reason, so an owner adds a new one; then review and approve that.")
            ->action('Open organisation payouts', route('administrator.payouts', ['tab' => 'organisations', 'org_payouts_status' => 'FAILED'])), $this->simulated);
    }

    private static function money(string $currency, int $amount): string
    {
        return Money::format($amount, $currency);
    }
}

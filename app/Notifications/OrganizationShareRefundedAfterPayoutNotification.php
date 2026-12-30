<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Enums\OrganizationEarningStatusEnum;
use App\Support\NotificationEntry;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-543 (P8-3): sent to every owner and admin of a provider organisation when a personal payment is refunded after
// the organisation's revenue share of it (SCRUM-542) was already claimed by an organisation payout (PROCESSING) or paid
// out (PAID_OUT) -- neither is changed automatically, so it needs manual follow-up. Sent by
// ReconcileRefundedTransactionEarningsAction, once (a replay finds the flag already written); the platform admins get
// RefundedEarningNeedsManualReviewNotification at the same time.
//
// Organisation-facing, so (SCRUM-546 rules): the amount, the status and the counsellor's display name only -- never the
// client or payer, a therapy/session name, the refund reason or the transaction reference.
class OrganizationShareRefundedAfterPayoutNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    // $shares: this organisation's only, snapshotted when flagged.
    /**
     * @param  array<int, array{id: int, organizationId: int, status: string, amount: int, currency: string, organizationName: ?string, counsellorName: ?string}>  $shares
     */
    // $simulated (SCRUM-568, SCRUM-561 M6): the refunded payment was simulated -- no real money was paid out, so
    // nothing needs recovering and the platform team isn't told (ReconcileRefundedTransactionEarningsAction).
    public function __construct(private int $organizationId, private array $shares, private bool $simulated = false)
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
        $organizationName = $this->shares[0]['organizationName'] ?? null;

        $mail = (new MailMessage)
            ->error()
            ->subject('A Refunded Payment Affects Your Organisation\'s Share')
            ->greeting("Hello {$notifiable->name}!")
            ->line(sprintf(
                'A payment from a client of one of %s counsellors was refunded after %s revenue share of it had already been paid out, or was already in a payout in progress, so it could not be reversed automatically.',
                $organizationName ? "{$organizationName}'s" : 'your organisation\'s',
                $organizationName ? 'the organisation\'s' : 'its',
            ));

        foreach ($this->shares as $share) {
            $mail->line(sprintf(
                'Counsellor %s -- share %s, %s.',
                $share['counsellorName'] ?? '(unknown)',
                $share['currency'].' '.number_format($share['amount'] / 100, 2),
                $share['status'] === OrganizationEarningStatusEnum::processing->value ? 'payout in progress' : 'paid out',
            ));
        }

        if ($this->simulated) {
            // SCRUM-569: the shared label says no money moved; this says what that means here.
            $mail->line('Nothing needs following up.');
        } else {
            $mail->line('This needs manual follow-up. The TalkTherapy team has been told.');
        }

        // SCRUM-569 (M7): the shared label (subject prefix, first line).
        return SimulatedPayments::labelMail($mail
            ->action('Go to My Organisations', route('organizations.mine.dashboard'))
            ->line("Thank you for choosing to 'TalkTherapy'."), $this->simulated);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $names = collect($this->shares)->pluck('counsellorName')->filter()->unique()->values();

        return [
            // No organisation earning ids (review): stored data an organisation admin can read, and sequential platform
            // ids -- only what present() needs.
            'organizationId' => $this->organizationId,
            'counsellorName' => $names->count() === 1 ? $names->first() : null,
            'amount' => array_sum(array_column($this->shares, 'amount')),
            'currency' => $this->shares[0]['currency'] ?? null,
            // SCRUM-568: only on a simulated one, so a real one's stored data is unchanged.
            ...($this->simulated ? ['simulated' => true] : []),
        ];
    }

    // In the notification center -- from the saved data only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        $counsellor = NotificationEntry::personName($data, 'counsellorName', 'one of your counsellors');
        $amount = is_int($data['amount'] ?? null) && is_string($data['currency'] ?? null)
            ? ' ('.$data['currency'].' '.number_format($data['amount'] / 100, 2).')'
            : '';

        if (! empty($data['simulated'])) {
            return new NotificationEntry(
                'A simulated refund affects your organisation\'s share',
                "A simulated payment from a client of {$counsellor} was refunded after your organisation's share{$amount} was paid out or claimed by a payout. No real money moved, so nothing needs following up.",
                NotificationEntry::link('organizations.mine.dashboard', []),
            );
        }

        return new NotificationEntry(
            'A refunded payment affects your organisation\'s share',
            "A payment from a client of {$counsellor} was refunded after your organisation's share{$amount} was paid out or claimed by a payout. It needs manual follow-up.",
            NotificationEntry::link('organizations.mine.dashboard', []),
        );
    }
}

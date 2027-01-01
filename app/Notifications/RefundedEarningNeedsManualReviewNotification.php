<?php

namespace App\Notifications;

use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Models\Transaction;
use App\Support\Money;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// Bugfix (2026-12-14): sent to 2 random platform admins (mirrors RefundExecutionFailedNotification)
// when ReconcileRefundedTransactionEarningsAction finds a refunded transaction's earning already
// claimed by a payout (PROCESSING) or paid out (PAID_OUT) -- neither is changed automatically, so a
// person has to decide how to recover it. Platform admins, not just the org's (when org-financed):
// payouts are theirs to handle, and a client-paid refund has no org to tell at all.
//
// SCRUM-543 (P8-3): also lists a provider organisation's revenue share in the same state ($shares), and says, for a
// flagged counsellor earning, how much of the payment was the organisation's share and where that share now stands --
// that part went to (or is owed to) a clinic, not the counsellor.
class RefundedEarningNeedsManualReviewNotification extends Notification implements ShouldQueue
{
    use Queueable;

    // $earnings and $shares: snapshotted when flagged -- only what reconciling a payout needs (no client
    // identity, therapy/session names or refund reason).
    /**
     * @param  array<int, array{id: int, status: string, payoutReference: ?string, counsellorName: ?string, organizationShare?: ?array{organizationEarningId: ?int, amount: int, currency: string, organizationName: ?string, status: ?string}}>  $earnings
     * @param  array<int, array{id: int, organizationId: int, status: string, amount: int, currency: string, organizationName: ?string, counsellorName: ?string, organizationNotified?: bool}>  $shares
     */
    public function __construct(private Transaction $transaction, private array $earnings, private array $shares = [])
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->error()
            ->subject('A Refunded Payment Needs Manual Review')
            ->greeting("Hello {$notifiable->name}!");

        if ($this->earnings) {
            $mail->line("Transaction \"{$this->transaction->reference}\" was refunded, but a counsellor's earning for it had already been paid out, or a payout for it is already in progress, so it could not be reversed automatically.");
        }

        foreach ($this->earnings as $earning) {
            $mail->line(sprintf(
                'Earning #%d -- %s, payout %s, counsellor %s.',
                $earning['id'],
                $earning['status'] === CounsellorEarningStatusEnum::processing->value ? 'payout in progress' : 'paid out',
                $earning['payoutReference'] ?? '(none)',
                $earning['counsellorName'] ?? '(unknown)',
            ));

            if ($share = $earning['organizationShare'] ?? null) {
                // Matched to the same share's own line below, when it was flagged too.
                $listed = in_array($share['organizationEarningId'] ?? null, array_column($this->shares, 'id'), true);

                $mail->line(sprintf(
                    '%s of this payment was the revenue share of the organisation %s, not part of this earning -- that share is %s%s.',
                    self::money($share['amount'], $share['currency']),
                    $share['organizationName'] ?? '(unknown)',
                    self::shareStatus($share['status']),
                    $listed ? " (organisation earning #{$share['organizationEarningId']})" : '',
                ));
            }
        }

        if (collect($this->earnings)->contains('status', CounsellorEarningStatusEnum::processing->value)) {
            $mail->line('If a payout in progress fails or has not been sent yet, its refunded earning is reversed automatically.');
        }

        if ($this->shares) {
            $mail->line("Transaction \"{$this->transaction->reference}\" was refunded, but an organisation's revenue share of it had already been paid out to the organisation, or an organisation payout for it is already in progress, so it could not be reversed automatically.");
        }

        foreach ($this->shares as $share) {
            $mail->line(sprintf(
                'Organisation earning #%d -- %s, %s, organisation %s, from counsellor %s; %s',
                $share['id'],
                self::shareStatus($share['status']),
                self::money($share['amount'], $share['currency']),
                $share['organizationName'] ?? '(unknown)',
                $share['counsellorName'] ?? '(unknown)',
                ($share['organizationNotified'] ?? false)
                    ? 'the organisation\'s admins have been told.'
                    : 'the organisation has no admins to tell -- recover it directly.',
            ));
        }

        // SCRUM-545 (P8-5): a failed or not-yet-sent organisation payout reverses its refunded shares too
        // (ProcessOrganizationPayoutJob, RecordOrganizationPayoutStatusAction).
        if (collect($this->shares)->contains('status', OrganizationEarningStatusEnum::processing->value)) {
            $mail->line('If an organisation payout in progress fails or has not been sent yet, its refunded share is reversed automatically.');
        }

        // SCRUM-569 (M7): never sent for a simulated payment today (SCRUM-568); labelled if it ever is.
        return SimulatedPayments::labelMail($mail
            ->line('Please decide how to recover any amount that has already been paid out.')
            ->line('Thank you for choosing to "TalkTherapy".'), (bool) $this->transaction->is_simulated);
    }

    public function toArray(object $notifiable): array
    {
        return [
            'transactionId' => $this->transaction->id,
            'counsellorEarningIds' => array_column($this->earnings, 'id'),
            'organizationEarningIds' => array_column($this->shares, 'id'),
        ];
    }

    private static function money(int $amount, string $currency): string
    {
        return Money::format($amount, $currency);
    }

    private static function shareStatus(?string $status): string
    {
        return match ($status) {
            OrganizationEarningStatusEnum::pending->value => 'still owed to the organisation',
            OrganizationEarningStatusEnum::processing->value => 'in an organisation payout in progress',
            OrganizationEarningStatusEnum::paidOut->value => 'paid out to the organisation',
            OrganizationEarningStatusEnum::reversed->value => 'reversed',
            default => 'not recorded',
        };
    }
}

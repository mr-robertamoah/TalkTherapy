<?php

namespace App\Notifications;

use App\Contracts\SentOnlyToAdministrators;
use App\Contracts\ShownInNotificationCenter;
use App\Enums\RefundStatusEnum;
use App\Models\Refund;
use App\Support\Money;
use App\Support\NotificationEntry;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-549: to the platform administrators (each one not involved in the payment), once per refund, when a refund has
// been PENDING or PROCESSING past the alert period and Paystack gave no definite answer (AlertStuckRefundsAction). Its
// payment's counsellor earnings stay out of payouts until it settles. Snapshotted when sent. Never the client's
// identity, the refund's reason or its reference: the refund's internal id (in the email only -- the notification
// center shows no ids), its amount, currency, status and age, and whether Paystack has given it a refund id.
class RefundStuckAdminNotification extends Notification implements SentOnlyToAdministrators, ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    private int $refundId;

    private int $amount;

    private string $currency;

    private string $status;

    private int $days;

    private bool $knownToPaystack;

    // SCRUM-569 (M7): the stuck-refund sweep checks real refunds only (AlertStuckRefundsAction); labelled if a simulated
    // one is ever sent.
    private bool $simulated = false;

    public function __construct(Refund $refund)
    {
        $this->simulated = (bool) $refund->is_simulated;
        $this->refundId = $refund->id;
        $this->amount = (int) $refund->amount;
        $this->currency = (string) $refund->currency;
        $this->status = (string) $refund->status;
        $this->days = (int) floor($refund->created_at->diffInDays(now()));
        $this->knownToPaystack = (bool) $refund->paystack_refund_id;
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
        $data = $this->toArray($notifiable);

        return SimulatedPayments::labelMail((new MailMessage)
            ->error()
            ->subject('A refund is stuck')
            ->greeting("Hello {$notifiable->name},")
            ->line(self::message($data))
            ->line("Refund #{$this->refundId}: ".self::money($data).", status {$this->status}, approved ".self::age($data).' ago.')
            ->line($this->knownToPaystack
                ? 'Paystack has a refund id for it, but did not report a final outcome when asked.'
                : 'Paystack never returned a refund id for it, so its status could not be looked up automatically.')
            ->line('What you can do: check the refund in the Paystack dashboard and follow up by hand. The daily check keeps asking Paystack and records the outcome once it is final. You will not be told about this refund again.')
            ->action('Open refunds', route('administrator.refund_requests')), $this->simulated);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'refundId' => $this->refundId,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'days' => $this->days,
            'knownToPaystack' => $this->knownToPaystack,
        ];
    }

    // In the notification center.
    public static function present(array $data): NotificationEntry
    {
        return new NotificationEntry('A refund is stuck', self::message($data), NotificationEntry::link('administrator.refund_requests', []));
    }

    private static function message(array $data): string
    {
        $state = match ($data['status'] ?? null) {
            RefundStatusEnum::pending->value => 'pending',
            RefundStatusEnum::processing->value => 'processing',
            default => 'in progress',
        };

        return 'A refund of '.self::money($data)." has been {$state} for ".self::age($data).' with no final answer from Paystack. The counsellor earnings from that payment stay out of payouts until it settles.';
    }

    private static function money(array $data): string
    {
        $currency = NotificationEntry::text($data, 'currency', '');
        $amount = is_numeric($data['amount'] ?? null) ? Money::amount((int) $data['amount']) : null;

        return $amount === null ? 'an unknown amount' : trim("{$currency} {$amount}");
    }

    private static function age(array $data): string
    {
        $days = is_numeric($data['days'] ?? null) ? (int) $data['days'] : null;

        return match (true) {
            $days === null => 'several days',
            $days === 1 => '1 day',
            default => "{$days} days",
        };
    }
}

<?php

namespace App\Support;

use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\CounsellorPayoutStatusSourceEnum;

// SCRUM-545 (P8-5): what SendPaystackTransferAction learned about one payout's transfer -- the status to record
// (CounsellorPayoutStatusEnum: counsellor and organisation payouts share it), where that came from
// (CounsellorPayoutStatusSourceEnum) and Paystack's reason, if any. The caller records it with its own
// Record*PayoutStatusAction, which is where each kind of payout settles its own earnings.
final class PaystackTransferOutcome
{
    public function __construct(
        public readonly string $status,
        public readonly string $source,
        public readonly ?string $message = null,
    ) {}

    // Paystack's answer (a transfer call, or a lookup by reference) as a status: success and failed/reversed are final;
    // anything else (pending, otp, received, processing) is still in flight, settled later by the webhook.
    public static function fromResponse(array $response, string $source): self
    {
        $status = match ($response['data']['status'] ?? null) {
            'success' => CounsellorPayoutStatusEnum::succeeded->value,
            'failed', 'reversed' => CounsellorPayoutStatusEnum::failed->value,
            default => CounsellorPayoutStatusEnum::processing->value,
        };

        return new self($status, $source, $response['data']['reason'] ?? null);
    }

    // SCRUM-565 (SCRUM-561 M3): a simulated payout's transfer -- nothing is sent (SendPaystackTransferAction never calls
    // Paystack for one). Final as succeeded, so its earnings end PAID_OUT; the flag on the payout and its earnings, and
    // this message in its status history, say no real money moved.
    public const SIMULATED_NOT_SENT = 'Simulated: not sent';

    public static function simulated(): self
    {
        return new self(CounsellorPayoutStatusEnum::succeeded->value, CounsellorPayoutStatusSourceEnum::initiate->value, self::SIMULATED_NOT_SENT);
    }

    public static function failed(string $message, string $source = CounsellorPayoutStatusSourceEnum::initiate->value): self
    {
        return new self(CounsellorPayoutStatusEnum::failed->value, $source, $message);
    }
}

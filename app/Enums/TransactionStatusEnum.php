<?php

namespace App\Enums;

use App\Traits\EnumTrait;

enum TransactionStatusEnum: string
{
    use EnumTrait;

    case pending = 'PENDING';
    case success = 'SUCCESS';
    case failed = 'FAILED';
    case abandoned = 'ABANDONED';
    // SCRUM-612: the payment succeeded at Paystack, but the price had changed since the checkout started
    // (TherapyPrice::changedSinceStart), so it was not accepted: it is refunded automatically and grants nothing. Terminal.
    case priceChanged = 'PRICE_CHANGED';
}

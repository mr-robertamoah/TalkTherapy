<?php

namespace App\Exceptions;

// SCRUM-561: the real Paystack client refused a call -- payments are simulated on this server (the switch is on), or
// the call carries a simulated record's identifier (SimulatedPayments::MARKER). Nothing was sent. It fails closed: a
// money path not yet converted to the simulated client errors here instead of charging, paying or refunding anyone.
class PaymentsSimulatedException extends AppException
{
    public const SWITCHED_ON = 'Payments are switched off on this server for testing, and this one can\'t be made yet.';

    public const SIMULATED_RECORD = 'This payment record was simulated, so it is never sent to the payment provider.';

    public static function switchedOn(): self
    {
        return new self(self::SWITCHED_ON, 503);
    }

    public static function simulatedRecord(): self
    {
        return new self(self::SIMULATED_RECORD, 409);
    }
}

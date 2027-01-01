<?php

namespace App\Support;

use App\Actions\Transaction\GetPayableAmountAction;
use App\Enums\TherapyPerPaymentEnum;
use App\Models\GroupTherapy;
use App\Models\Session;

// SCRUM-595: the price of one member's place in a group -- what the member would pay themselves -- in minor units, the
// one answer for an organisation's card charge, a retainer's invoice lines and the organisation's group place cap. A
// group paid once per therapy (PER_THERAPY) costs the group's price whichever of its sessions is asked about (never an
// in-person session's price); a group paid per session costs that session's price (GetPayableAmountAction: its
// in-person price for an in-person session). Null when there is no price (or none above zero).
final class GroupPlacePrice
{
    public static function minorFor(GroupTherapy|Session $for): ?int
    {
        $payable = GetPayableAmountAction::new()->execute(self::pricedBy($for));

        if (! isset($payable['amount']) || $payable['amount'] === '' || (float) $payable['amount'] <= 0) {
            return null;
        }

        return Money::toMinor($payable['amount']);
    }

    public static function currencyFor(GroupTherapy|Session $for): ?string
    {
        $currency = GetPayableAmountAction::new()->execute(self::pricedBy($for))['currency'] ?? null;

        return $currency ? strtoupper($currency) : null;
    }

    // What carries the price of the place: the group for a per-therapy group, else the session.
    private static function pricedBy(GroupTherapy|Session $for): GroupTherapy|Session
    {
        $group = $for instanceof Session ? $for->for : $for;

        return $group instanceof GroupTherapy && data_get($group->payment_data, 'per') === TherapyPerPaymentEnum::therapy->value
            ? $group
            : $for;
    }
}

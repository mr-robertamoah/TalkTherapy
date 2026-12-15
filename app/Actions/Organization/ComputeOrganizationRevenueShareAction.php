<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use InvalidArgumentException;

// SCRUM-542 (P8-2): the ONE place a provider organisation's revenue share of a counsellor earning is computed
// (documentation/provider-organisation-payouts-proposal.md, sections 5 and 6) -- pure: integers in, integers out, no
// reads. Minor units and basis points throughout, like ComputeCounsellorCompensationShareAction next to it.
//
// - The share is taken from the base: gross minus the platform fee that would apply WITHOUT any waiver. A waived fee
//   is the platform's gift to the counsellor (SCRUM-475), so the counsellor keeps all of it and the organisation's share
//   doesn't grow with it.
// - share = intdiv(base * bps, 10000), rounded down -- any part of a pesewa stays with the counsellor.
// - net = gross - fee actually taken - share, so fee + share + net is always gross: nothing is paid out beyond what was
//   collected. (base <= gross - fee and bps <= 10000 already keep the share within that; see the defensive cap below.)
class ComputeOrganizationRevenueShareAction extends Action
{
    public const MAX_BPS = 10000;

    /**
     * @return array{baseAmount: int, amount: int, netAmount: int}
     */
    public function execute(int $grossAmount, int $feeAmount, int $waivedFeeAmount, int $shareBps): array
    {
        if ($shareBps < 0 || $shareBps > self::MAX_BPS) {
            throw new InvalidArgumentException('A revenue share must be between 0 and 10000 basis points.');
        }

        if ($grossAmount < 0 || $feeAmount < 0 || $waivedFeeAmount < 0) {
            throw new InvalidArgumentException('Earning amounts cannot be negative.');
        }

        $baseAmount = max(0, $grossAmount - $feeAmount - $waivedFeeAmount);

        // Never let the multiplication overflow into a float (PHP has no integer-overflow error) -- the same guard as
        // ComputeCounsellorCompensationShareAction's.
        if ($baseAmount > 0 && $shareBps > intdiv(PHP_INT_MAX, $baseAmount)) {
            throw new InvalidArgumentException('The earning is too large to compute a revenue share safely.');
        }

        $afterFee = max(0, $grossAmount - $feeAmount);
        // Unreachable while bps <= 10000 (the share can't exceed base, and base <= gross - fee) -- kept as defence only,
        // so a future change to the base rule can never pay out more than was collected.
        $amount = min(intdiv($baseAmount * $shareBps, self::MAX_BPS), $afterFee);

        return [
            'baseAmount' => $baseAmount,
            'amount' => $amount,
            'netAmount' => $afterFee - $amount,
        ];
    }
}

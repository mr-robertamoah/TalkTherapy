<?php

namespace App\Support;

// SCRUM-541 (P8-1): a revenue share is stored in basis points (1500 = 15%); people see it as a percentage with at most
// two decimals and no trailing zeros ("15", "12.5", "0.25") -- the same as resources/js/Support/organizationStatus.js's
// revenueSharePercent().
class RevenueShare
{
    public static function percent(int $bps): string
    {
        return rtrim(rtrim(number_format($bps / 100, 2, '.', ''), '0'), '.');
    }
}

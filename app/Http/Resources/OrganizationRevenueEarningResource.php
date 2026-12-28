<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-546 (P8-6): one row of the organisation revenue page's earnings -- the totals of its revenue shares for one
// calendar month, counsellor, currency, status and share % (GetOrganizationEarningHistoryAction). Only those totals and
// the counsellor's id and name: never a payment, transaction, reference, client, therapy, session or refund (SCRUM-542
// security review). Never PaymentHistoryRowResource, whose earning rows label the payment.
class OrganizationRevenueEarningResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'month' => $this->month,
            'counsellor' => ['id' => (int) $this->counsellor_id, 'name' => $this->counsellor_name],
            'currency' => $this->currency,
            'status' => $this->status,
            'shareBps' => (int) $this->share_bps,
            // SCRUM-567 (SCRUM-561 M5): shares of simulated payments -- labelled "This is what you would have had as
            // payout" (rows are grouped by the flag, so a total is all one or all the other).
            'isSimulated' => (bool) $this->is_simulated,
            'shares' => (int) $this->shares,
            'baseTotal' => (int) $this->base_total,
            'amountTotal' => (int) $this->amount_total,
        ];
    }
}

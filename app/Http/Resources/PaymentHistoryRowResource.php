<?php

namespace App\Http\Resources;

use App\Actions\Transaction\ResolveTransactionSubjectAction;
use App\Enums\CounsellorEarningStatusEnum;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\GroupTherapy;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Support\PaymentSubjectLabel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

// SCRUM-529: one money row of any payment-history view -- a payment (Transaction), an earning (CounsellorEarning) or
// a payout (CounsellorPayout), in one shape so every screen (client, counsellor, organisation, guardian) renders the
// same thing. Amounts are minor units with their currency.
//
// What a row never carries: a therapy's or session's own `name` (client free text -- PaymentSubjectLabel), a refund's
// `reason` (the client's free text), a refund's or payment's Paystack identifiers beyond our own payment reference,
// or an organisation charge's breakdown (SCRUM-420: their terms with the counsellors). Relations are read only when
// the listing action loaded them, so a row never queries on its own.
class PaymentHistoryRowResource extends JsonResource
{
    public const KIND_PAYMENT = 'payment';

    public const KIND_EARNING = 'earning';

    public const KIND_PAYOUT = 'payout';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return match (true) {
            $this->resource instanceof CounsellorEarning => $this->earning($this->resource),
            $this->resource instanceof CounsellorPayout => $this->payout($this->resource),
            default => $this->payment($this->resource),
        };
    }

    // SCRUM-530: a payment an organisation made for the person (organization_id set) is "paid by your organisation",
    // without its amount or its refunds' amounts -- the data export's rule (ExportYourDataAction): the amount is the
    // organisation's and the counsellor's terms. Only the organisation's own ledger shows it
    // (OrganizationFinancedTransactionResource::showsOrganizationAmounts()).
    private function payment(Transaction $transaction): array
    {
        $subject = $this->subjectOf($transaction);
        $paidByOrganization = ! is_null($transaction->organization_id);
        $withAmount = ! $paidByOrganization || $this->showsOrganizationAmounts();

        return [
            'id' => $transaction->id,
            'kind' => self::KIND_PAYMENT,
            'reference' => $transaction->reference,
            'amount' => $withAmount ? $transaction->amount : null,
            'currency' => $withAmount ? $transaction->currency : null,
            'status' => $transaction->status,
            'paidByOrganization' => $paidByOrganization,
            ...$this->subject($subject),
            'refunds' => $this->refunds($transaction, withAmounts: $withAmount),
            'reversal' => null,
            'createdAt' => $transaction->created_at,
        ];
    }

    // The counsellor's own share. The payment it came from may have paid other counsellors too (a group, an
    // organisation charge), so its refunds are attached without their amounts -- the reversal says what this
    // counsellor lost.
    private function earning(CounsellorEarning $earning): array
    {
        $fromRetainer = ! is_null($earning->organization_invoice_line_id);
        $reversed = $earning->status === CounsellorEarningStatusEnum::reversed->value;

        return [
            'id' => $earning->id,
            'kind' => self::KIND_EARNING,
            'reference' => null,
            'amount' => $earning->net_amount,
            'grossAmount' => $earning->gross_amount,
            'feeAmount' => $earning->fee_amount,
            'commissionFree' => $earning->platform_fee_waiver_id !== null,
            // SCRUM-532: what the fee would have been, had it not been waived (0 when it was taken).
            'waivedFeeAmount' => (int) $earning->waived_fee_amount,
            // SCRUM-532: an organisation paid -- a retainer invoice, or a charge made for the client -- never which one.
            'paidByOrganization' => $fromRetainer || ! is_null($earning->transaction?->organization_id),
            'currency' => $earning->currency,
            'status' => $earning->status,
            // SCRUM-532: the counsellor's own labels (PaymentSubjectLabel::forCounsellorEarning) -- a therapy by number and
            // start date, a session by its date; never the client or a name they typed.
            ...($fromRetainer
                ? ['subjectType' => 'Session', 'subjectLabel' => PaymentSubjectLabel::forCounsellorSession($earning->organizationInvoiceLine?->session)]
                : $this->earningSubject($earning->transaction)),
            'refunds' => $earning->transaction ? $this->refunds($earning->transaction, withAmounts: false) : [],
            'reversal' => $reversed ? [
                'amount' => $earning->net_amount,
                'currency' => $earning->currency,
                // The action loads only the REVERSED history rows, newest first.
                'reversedAt' => ($earning->relationLoaded('statusHistories') ? $earning->statusHistories->first()?->created_at : null)
                    ?? $earning->updated_at,
            ] : null,
            'createdAt' => $earning->created_at,
        ];
    }

    private function payout(CounsellorPayout $payout): array
    {
        return [
            'id' => $payout->id,
            'kind' => self::KIND_PAYOUT,
            'reference' => $payout->reference,
            'amount' => $payout->amount,
            'currency' => $payout->currency,
            'status' => $payout->status,
            // SCRUM-532: how many earnings it claims, when the listing counted them (withCount).
            'earningsCount' => array_key_exists('earnings_count', $payout->getAttributes()) ? (int) $payout->earnings_count : null,
            'subjectType' => null,
            'subjectLabel' => null,
            'refunds' => [],
            'reversal' => null,
            'createdAt' => $payout->created_at,
        ];
    }

    // Whether a payment an organisation made shows its amount -- only on the organisation's own ledger.
    protected function showsOrganizationAmounts(): bool
    {
        return false;
    }

    // Only a therapy, session or group place is a subject a row can name -- anything else (an organisation's
    // retainer settlement or payment-method check) has none.
    protected function subjectOf(Transaction $transaction): Therapy|GroupTherapy|null
    {
        $for = $transaction->for;

        return $for instanceof Therapy || $for instanceof GroupTherapy || $for instanceof Session
            ? ResolveTransactionSubjectAction::new()->execute($for)
            : null;
    }

    private function earningSubject(?Transaction $transaction): array
    {
        if (is_null($transaction)) {
            return ['subjectType' => null, 'subjectLabel' => null];
        }

        $for = $transaction->for;

        return [
            'subjectType' => match (true) {
                $for instanceof Session => 'Session',
                $for instanceof GroupTherapy => 'GroupTherapy',
                $for instanceof Therapy => 'Therapy',
                default => null,
            },
            'subjectLabel' => PaymentSubjectLabel::forCounsellorEarning($transaction),
        ];
    }

    private function subject(Therapy|GroupTherapy|null $subject): array
    {
        return [
            'subjectType' => $subject instanceof GroupTherapy ? 'GroupTherapy' : ($subject instanceof Therapy ? 'Therapy' : null),
            'subjectLabel' => PaymentSubjectLabel::forSubject($subject),
        ];
    }

    private function refunds(Transaction $transaction, bool $withAmounts): array
    {
        $refunds = $transaction->relationLoaded('refunds') ? $transaction->refunds : new Collection;

        return $refunds->map(fn (Refund $refund) => [
            'id' => $refund->id,
            'amount' => $withAmounts ? $refund->amount : null,
            'currency' => $refund->currency,
            'status' => $refund->status,
            'createdAt' => $refund->created_at,
        ])->values()->all();
    }
}

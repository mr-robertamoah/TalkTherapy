<?php

namespace App\Http\Resources;

use App\Actions\Transaction\EnsureTransactionIsRefundEligibleAction;
use App\Actions\Transaction\ResolveTransactionSubjectAction;
use App\Enums\CounsellorEarningStatusEnum;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\GroupTherapy;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\GuardianPayment;
use App\Support\PaymentSubjectLabel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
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

    // SCRUM-531: whether payment rows say if they have a receipt -- set by ownPayments() only.
    protected bool $withReceipts = false;

    // SCRUM-531: the signed-in person's own payments ("Your payments"), each saying whether it has a PDF receipt.
    // Only there: a receipt is the payer's alone (GetPaymentReceiptAction), so no other view offers one.
    public static function ownPayments(mixed $resource): AnonymousResourceCollection
    {
        $collection = static::collection($resource);
        $collection->collection->each(function (self $row) {
            $row->withReceipts = true;
        });

        return $collection;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return match (true) {
            $this->resource instanceof CounsellorEarning => $this->earning($this->resource),
            $this->resource instanceof CounsellorPayout => $this->payout($this->resource),
            default => $this->payment($this->resource, $request),
        };
    }

    // SCRUM-530: a payment an organisation made for the person (organization_id set) is "paid by your organisation",
    // without its amount or its refunds' amounts -- the data export's rule (ExportYourDataAction): the amount is the
    // organisation's and the counsellor's terms. Only the organisation's own ledger shows it
    // (OrganizationFinancedTransactionResource::showsOrganizationAmounts()).
    private function payment(Transaction $transaction, Request $request): array
    {
        $subject = $this->subjectOf($transaction);
        $paidByOrganization = ! is_null($transaction->organization_id);
        $withAmount = ! $paidByOrganization || $this->showsOrganizationAmounts();
        $paidBy = $this->paidBy($transaction, $request->user());

        return [
            'id' => $transaction->id,
            'kind' => self::KIND_PAYMENT,
            'reference' => $transaction->reference,
            'amount' => $withAmount ? $transaction->amount : null,
            'currency' => $withAmount ? $transaction->currency : null,
            'status' => $transaction->status,
            // SCRUM-561: made while payments were simulated -- labelled wherever it is shown (SimulatedBadge).
            'isSimulated' => (bool) $transaction->is_simulated,
            'paidByOrganization' => $paidByOrganization,
            ...$paidBy,
            // SCRUM-531: whether this payment has a PDF receipt -- only on the payer's own page (ownPayments()); the
            // guardian's view of a ward and the organisation's ledger never carry it. SCRUM-620: and only to the person
            // who paid it (GetPaymentReceiptAction's rule) -- a ward's page lists a payment their guardian made too.
            ...($this->withReceipts ? ['receiptAvailable' => $transaction->hasClientReceipt() && $transaction->isPaidBy($request->user())] : []),
            ...($this->withReceipts ? $this->refundRequest($transaction, $request->user()) : []),
            // SCRUM-620 (security review): a payment made for a former ward is named as a receipt names it -- no counsellor.
            ...$this->subject($subject, nameless: $paidBy['paidForFormerWard']),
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
            // SCRUM-542: the provider organisation's revenue share taken from this earning, and that organisation's
            // name (only with a share, and only when the listing loaded it). Earning rows are the counsellor's own.
            'organizationShareAmount' => (int) $earning->organization_share_amount,
            'organizationName' => $earning->organization_share_amount > 0 && $earning->relationLoaded('revenueShareOrganization')
                ? $earning->revenueShareOrganization?->name
                : null,
            // SCRUM-532: an organisation paid -- a retainer invoice, or a charge made for the client -- never which one.
            'paidByOrganization' => $fromRetainer || ! is_null($earning->transaction?->organization_id),
            'currency' => $earning->currency,
            'status' => $earning->status,
            'isSimulated' => (bool) $earning->is_simulated,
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
            'isSimulated' => (bool) $payout->is_simulated,
            // SCRUM-532: how many earnings it claims, when the listing counted them (withCount).
            'earningsCount' => array_key_exists('earnings_count', $payout->getAttributes()) ? (int) $payout->earnings_count : null,
            'subjectType' => null,
            'subjectLabel' => null,
            'refunds' => [],
            'reversal' => null,
            'createdAt' => $payout->created_at,
        ];
    }

    // SCRUM-620 (SCRUM-593; the product owner's decisions): who paid, when it wasn't the person whose place it is (a
    // guardian paid for their ward) -- said relative to the viewer, as labels, never the payer's account:
    // - `paidBy`: null when the place's own client paid; 'you' (the viewer paid); 'guardian' (the viewer's place -- the
    //   ward sees "Paid by your guardian <name>", `paidByName`, nameless when that account is gone); 'another_guardian'
    //   (a guardian looking at their ward's payments that another guardian made).
    // - `paidForName`: the ward's name, on a payment the viewer made for someone else's place ("For <name>") -- only
    //   while the viewer is still that ward's guardian that counts and the ward a minor (SCRUM-534's rule, the product
    //   owner's decision in the SCRUM-620 review). Otherwise `paidForFormerWard` ("For a former ward"), and the subject
    //   is labelled as on a receipt.
    // Only on the person's own page and the guardian's view of a ward -- the organisation ledger overrides payment() and
    // never reads these (its rows are the member's own, organization_id set, so payer = beneficiary).
    private function paidBy(Transaction $transaction, ?User $viewer): array
    {
        $none = ['paidBy' => null, 'paidByName' => null, 'paidForName' => null, 'paidForFormerWard' => false];

        // SCRUM-621: GuardianPayment's one rule for "a guardian paid for someone else's place".
        if (! GuardianPayment::applies($transaction) || ! $viewer) {
            return $none;
        }

        $viewerPaid = $transaction->isPaidBy($viewer);
        $viewersPlace = (int) $transaction->user_id === (int) $viewer->id;
        $namesWard = $viewerPaid && ! $viewersPlace && $transaction->payerStillGuardsBeneficiary === true;

        return [
            'paidBy' => match (true) {
                $viewerPaid => 'you',
                $viewersPlace => 'guardian',
                default => 'another_guardian',
            },
            'paidByName' => $viewersPlace ? GuardianPayment::nameOf($transaction->relationLoaded('payer') ? $transaction->payer : null) : null,
            'paidForName' => $namesWard ? GuardianPayment::nameOf($transaction->user) : null,
            'paidForFormerWard' => $viewerPaid && ! $viewersPlace && ! $namesWard,
        ];
    }

    // SCRUM-623 (SCRUM-593; the user's decision: "only the paying guardian can request one"): on the payer's own page, a
    // payment they made for someone else's place (a guardian for their ward) offers "Request a refund" -- the only way
    // they can, since the refund control on the therapy page is for its participants. `canRequestRefund` is the server's
    // own rule (RequestRefundAction: the payer; EnsureTransactionIsRefundEligibleAction, from what the listing loaded);
    // `refundRequestPending` says one is waiting for an administrator; `refundRequestRejected` that the last one was
    // declined (they may ask again, as the therapy page says). Kept after the guardianship ends or the ward turns 18: it is
    // still their money (SCRUM-621's decision). Every other row -- a person's own payment (refunded from its therapy page,
    // as before), a ward's row their guardian paid -- answers false to all three.
    private function refundRequest(Transaction $transaction, ?User $viewer): array
    {
        $payersRowForSomeoneElse = GuardianPayment::applies($transaction) && $transaction->isPaidBy($viewer);
        $pending = $payersRowForSomeoneElse && $transaction->refundRequestPending === true;

        $can = $payersRowForSomeoneElse && $transaction->refundRequestPending !== null
            && EnsureTransactionIsRefundEligibleAction::allowsListed($transaction, $pending);

        return [
            'canRequestRefund' => $can,
            'refundRequestPending' => $pending,
            // The latest request was declined, and they may ask again -- "Your previous refund request was declined."
            'refundRequestRejected' => $can && $transaction->refundRequestRejected === true,
        ];
    }

    // Whether a payment an organisation made shows its amount -- only on the organisation's own ledger.
    protected function showsOrganizationAmounts(): bool
    {
        return false;
    }

    // Only a therapy, session or group place is a subject a row can name (ResolveTransactionSubjectAction).
    protected function subjectOf(Transaction $transaction): Therapy|GroupTherapy|null
    {
        return ResolveTransactionSubjectAction::new()->forTransaction($transaction);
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

    private function subject(Therapy|GroupTherapy|null $subject, bool $nameless = false): array
    {
        return [
            'subjectType' => $subject instanceof GroupTherapy ? 'GroupTherapy' : ($subject instanceof Therapy ? 'Therapy' : null),
            'subjectLabel' => $nameless ? PaymentSubjectLabel::forReceipt($subject) : PaymentSubjectLabel::forSubject($subject),
        ];
    }

    private function refunds(Transaction $transaction, bool $withAmounts): array
    {
        return self::refundRows($transaction->relationLoaded('refunds') ? $transaction->refunds : new Collection, $withAmounts);
    }

    // SCRUM-533: the one refund shape, also used for a retainer invoice's settlement refunds (OrganizationInvoiceResource).
    public static function refundRows(Collection $refunds, bool $withAmounts = true): array
    {
        return $refunds->map(fn (Refund $refund) => [
            'id' => $refund->id,
            'amount' => $withAmounts ? $refund->amount : null,
            'currency' => $refund->currency,
            'status' => $refund->status,
            'isSimulated' => (bool) $refund->is_simulated,
            'createdAt' => $refund->created_at,
        ])->values()->all();
    }
}

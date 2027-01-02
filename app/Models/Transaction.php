<?php

namespace App\Models;

use App\Enums\RefundStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Support\AdminAuthority;
use App\Support\AdminInvolvement;
use App\Traits\Simulatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class Transaction extends Model
{
    use HasFactory, Simulatable;

    // What a client's own payment can be for (a therapy, session or group place) -- the client's payment history
    // (GetUserTransactionHistoryAction) and receipts (hasClientReceipt()) both list these.
    public const CLIENT_SUBJECT_TYPES = [Therapy::class, Session::class, GroupTherapy::class];

    protected $fillable = ['for_type', 'for_id', 'user_id', 'payer_id', 'organization_id', 'reference', 'amount', 'currency', 'status', 'breakdown', 'member_anonymous', 'price_snapshot', 'authorization_url'];

    // SCRUM-420: an organisation card charge's split between counsellors -- their terms with the organisation, so
    // never sent to the member who paid (TransactionController returns this model as JSON).
    // SCRUM-612: price_snapshot (the price the payment was started at) and authorization_url (the payer's own checkout
    // link) are internal bookkeeping, never sent either.
    // SCRUM-619 (SCRUM-593): payer_id (who paid, when not the client themselves -- a guardian) is never sent either.
    protected $hidden = ['breakdown', 'price_snapshot', 'authorization_url', 'payer_id'];

    protected $casts = [
        'amount' => 'integer',
        'breakdown' => 'array',
        // SCRUM-535: an organisation charge's member was anonymous in what it paid for, when it was made (true unless set).
        'member_anonymous' => 'boolean',
        // SCRUM-612: the price this payment was started at (TherapyPrice::snapshotOfPayable), null on older rows.
        'price_snapshot' => 'array',
    ];

    // SCRUM-619 (SCRUM-593 M1): `user_id` is whose place this payment is for (the beneficiary); `payer_id` is who paid.
    // They are the same person unless a guardian paid for their ward's place, so a row written without a payer is paid
    // by its beneficiary -- this is the one place that default lives.
    protected static function booted(): void
    {
        static::creating(function (Transaction $transaction) {
            $transaction->payer_id ??= $transaction->user_id;
        });
    }

    // TT-7.3b-a/SCRUM-231 (security-engineer finding): `for` (this relation) and `organization()`
    // below are two deliberately distinct, non-overlapping "organization" concepts on this same
    // model -- `for` being an Organization means this transaction's SUBJECT is the org itself
    // (e.g. a payment-instrument-registration charge, InitiateOrganizationPaymentInstrumentRegistrationAction);
    // `organization_id`/`organization()` means an org FINANCED a Therapy/Session/GroupTherapy
    // payment on a member's behalf (TT-7.3a) -- `for` is never an Organization AND
    // `organization_id` set on the same row. A query filtering by one will silently miss the
    // other; don't conflate them.
    public function for()
    {
        return $this->morphTo();
    }

    // SCRUM-531: the one rule for "this payment has a client PDF receipt" (GetPaymentReceiptAction,
    // PaymentHistoryRowResource::ownPayments()): it succeeded, the person paid it themselves (an organisation's payment
    // is the organisation's terms, never shown to the member -- SCRUM-530), and it was for a therapy, session or group
    // place. Who may download it is the action's: only the payer.
    public function hasClientReceipt(): bool
    {
        return $this->status === TransactionStatusEnum::success->value
            && is_null($this->organization_id)
            && in_array($this->for_type, self::CLIENT_SUBJECT_TYPES, true);
    }

    // SCRUM-587 (M3) / SCRUM-589: whether an administrator is too close to this payment to see it in full on an admin list
    // or act on it (a refund of it, a failed refund): for or paid by one of their parties (AdminInvolvement::isParty), financed
    // by an organisation of theirs, or for a therapy, group or session they aren't overseeing (AdminAuthority::over,
    // deleted ones too). One erased from the database altogether is nobody's care any more and is judged by its parties
    // only. A payment for something else (an organisation's bill or card) goes by the organisation rule.
    public function involvesAdmin(User $admin): bool
    {
        $organizations = AdminInvolvement::organizationIds($admin);

        // SCRUM-620 (SCRUM-593): both parties to a payment -- whose place it is and who paid (a guardian).
        if (AdminInvolvement::isParty($admin, User::class, $this->user_id)
            || ($this->payer_id && AdminInvolvement::isParty($admin, User::class, $this->payer_id))
            || ($this->organization_id && in_array((int) $this->organization_id, $organizations, true))) {
            return true;
        }

        if (in_array($this->for_type, [Therapy::class, GroupTherapy::class, Session::class], true)) {
            $care = ($this->relationLoaded('for') ? $this->for : null) ?? $this->for_type::withTrashed()->find($this->for_id);

            // Assumes a Therapy, GroupTherapy or Session is never hard-deleted in the app (all soft-delete, found above with
            // withTrashed): only one erased from the database by hand reaches the parties-only answer.
            return $care !== null && ! AdminAuthority::over($admin, $care);
        }

        $paidFor = $this->for;
        $organizationId = $paidFor instanceof Organization ? $paidFor->id : $paidFor?->getAttribute('organization_id');

        return $organizationId !== null && in_array((int) $organizationId, $organizations, true);
    }

    // The beneficiary: whose therapy, session or group place this payment is for.
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // SCRUM-619: who paid -- the beneficiary themselves, or (SCRUM-593) their guardian.
    public function payer()
    {
        return $this->belongsTo(User::class, 'payer_id');
    }

    // Null when this transaction was paid personally, not through an organization.
    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function statusHistories()
    {
        return $this->hasMany(TransactionStatusHistory::class);
    }

    // TT-7.6b/SCRUM-226: never populated for an org-financed transaction (organization_id set) --
    // that split is TT-7.3b's job, layered on top of this payout mechanism once it exists.
    public function earnings()
    {
        return $this->hasMany(CounsellorEarning::class);
    }

    // TT-7.7a/SCRUM-249: 1:many -- naturally partial-refund-friendly for later, even though this
    // epic is full-refund-only for now.
    public function refunds()
    {
        return $this->hasMany(Refund::class);
    }

    // TT-7.7b/SCRUM-250: lets TherapyResource/SessionResource eager-load "is there a refund
    // request (any status) for this transaction" without a bespoke N+1-prone lookup per row --
    // mirrors Organization::latestFailedInvoice()'s own ofMany-with-constraint shape. `Request` is
    // polymorphic against `for`, so this is the reverse of Request::for()'s own morphTo().
    public function latestRefundRequest(): MorphOne
    {
        return $this->morphOne(Request::class, 'for')
            ->ofMany(['created_at' => 'max'], function ($query) {
                $query->where('type', RequestTypeEnum::refund->value);
            });
    }

    // TT-7.7e/SCRUM-253: lets TherapyResource/SessionResource surface "has this transaction
    // actually been refunded" (distinct from `latestRefundRequest`'s PENDING/REJECTED ask-time
    // state) without a bespoke lookup -- at most one can ever exist per transaction, since
    // EnsureTransactionIsRefundEligibleAction (RefundStatusEnum::activeValues()) blocks any further refund
    // attempt once one has succeeded.
    public function successfulRefund(): HasOne
    {
        return $this->hasOne(Refund::class)->where('status', RefundStatusEnum::success->value);
    }

    // SCRUM-612: paid after the price changed, so refunded automatically and never accepted.
    public function wasRefusedForPriceChange(): bool
    {
        return $this->status === TransactionStatusEnum::priceChanged->value;
    }

    // SCRUM-595: refused and refunded automatically -- for a price change (SCRUM-612) or because the member's group place
    // was already paid for. Either way it unlocked nothing.
    public function wasRefusedAutomatically(): bool
    {
        return in_array($this->status, [TransactionStatusEnum::priceChanged->value, TransactionStatusEnum::alreadyPaid->value], true);
    }

    public function isSuccessful(): bool
    {
        return $this->status === TransactionStatusEnum::success->value;
    }

    // SCRUM-620 (SCRUM-593): whether $user paid this -- strictly on payer_id, as scopePaidBy() and the refund, receipt and
    // verify checks read it (only the payer may ask for its refund or download its receipt).
    public function isPaidBy(?User $user): bool
    {
        return $user !== null && $this->payer_id !== null && (int) $this->payer_id === (int) $user->id;
    }

    // SCRUM-620: paid by someone other than the person whose place it is -- a guardian for their ward. A row with no
    // payer recorded is its beneficiary's own (the creating default).
    public function paidForSomeoneElse(): bool
    {
        return $this->payer_id !== null && (int) $this->payer_id !== (int) $this->user_id;
    }

    // SCRUM-620 (security review): set by GetUserTransactionHistoryAction on a row a guardian paid -- whether its payer is
    // still the beneficiary's guardian that counts while they are a minor (User::isActiveGuardianOfMinor), so the payer's
    // own history names the ward only while it may (SCRUM-534's rule). A plain property: never stored, never serialised.
    public ?bool $payerStillGuardsBeneficiary = null;

    // SCRUM-623: set by GetUserTransactionHistoryAction on a row a guardian paid -- whether a refund request for it is
    // waiting for an administrator, so the payer's row can offer "Request a refund" (or say it is waiting) without a
    // query of its own. A plain property, like the one above.
    public ?bool $refundRequestPending = null;

    // SCRUM-623 (review): set with the one above -- whether this payment's latest refund request was declined, so the row
    // can say so (as the therapy page does) while offering to ask again.
    public ?bool $refundRequestRejected = null;

    // SCRUM-619: payments this person paid themselves, whoever they were for. On an organisation-financed row payer_id is
    // the member (the organisation paid), so "paid with their own card" also needs whereNull('organization_id').
    public function scopePaidBy($query, User $payer)
    {
        return $query->where('payer_id', $payer->id);
    }

    public function scopeWhereReference($query, string $reference)
    {
        return $query->where('reference', $reference);
    }
}

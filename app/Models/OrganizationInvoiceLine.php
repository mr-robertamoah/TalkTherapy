<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrganizationInvoiceLine extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_invoice_id', 'session_id', 'user_id', 'per_therapy_group_id', 'counsellor_id', 'net_amount', 'fee_amount', 'currency',
        'platform_fee_waiver_id', 'waived_fee_amount', 'member_anonymous',
    ];

    protected $casts = [
        'net_amount' => 'integer',
        'fee_amount' => 'integer',
        'waived_fee_amount' => 'integer',
        // SCRUM-535: the member was anonymous in the session's therapy or group when the line was recorded (true unless set).
        'member_anonymous' => 'boolean',
    ];

    // SCRUM-616: of $sessionIds, those with a retainer invoice line for $userId -- the organisation was billed for that
    // person's place in it, so it counts as paid for them: the strict gate opens it (a session held before a client's
    // opt-out, or a group session billed under the rule before SCRUM-616) and no one may charge for it again.
    /** @return array<int, int> */
    public static function billedSessionIds(int $userId, array $sessionIds): array
    {
        if ($sessionIds === []) {
            return [];
        }

        return self::query()->where('user_id', $userId)->whereIn('session_id', $sessionIds)
            ->distinct()->pluck('session_id')->map(fn ($id) => (int) $id)->all();
    }

    // SCRUM-616: whether $payable is paid for $userId by a retainer invoice line -- a session: a line for it; a group paid
    // once for the whole: a line on any of its sessions (the rule before SCRUM-616 billed such a group's whole price on one
    // line). Never a one-to-one therapy as a whole (security N1): a retainer bills it session by session, so one line pays
    // for that session only, never the whole therapy.
    public static function billedFor(int $userId, Therapy|GroupTherapy|Session $payable): bool
    {
        return match (true) {
            $payable instanceof Session => self::query()->where('user_id', $userId)->where('session_id', $payable->id)->exists(),
            $payable instanceof GroupTherapy => self::anySessionBilled($userId, $payable),
            default => false,
        };
    }

    // SCRUM-616: whether any session of $for has a retainer invoice line for $userId.
    public static function anySessionBilled(int $userId, Therapy|GroupTherapy $for): bool
    {
        return self::query()->where('user_id', $userId)
            ->whereIn('session_id', Session::withTrashed()->select('id')->where('for_type', $for::class)->where('for_id', $for->id))
            ->exists();
    }

    public function organizationInvoice()
    {
        return $this->belongsTo(OrganizationInvoice::class);
    }

    public function session()
    {
        return $this->belongsTo(Session::class);
    }

    // SCRUM-596: on the one line per counsellor a member's retainer is billed for a group paid for once per therapy.
    // SCRUM-616: inert -- a retainer no longer bills any group session, so nothing sets it now; kept for the lines that
    // carry it (and their unique key), read by nothing but history.
    public function perTherapyGroup()
    {
        return $this->belongsTo(GroupTherapy::class, 'per_therapy_group_id')->withTrashed();
    }

    // The member the line is for.
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function counsellor()
    {
        // withTrashed: mirrors Therapy::counsellor()'s own precedent -- the settlement gap
        // between a session occurring and month-end settlement can be weeks (the whole reason
        // this line's amount is locked in at held-time rather than recomputed later), long enough
        // for the counsellor to have since deleted their account. An already-earned line must
        // still generate its CounsellorEarning regardless.
        return $this->belongsTo(Counsellor::class)->withTrashed();
    }

    // TT-7.10a/SCRUM-467: the fee-free period this line's fee was waived under, decided when the line was recorded.
    public function platformFeeWaiver()
    {
        return $this->belongsTo(PlatformFeeWaiver::class);
    }
}

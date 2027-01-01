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

    public function organizationInvoice()
    {
        return $this->belongsTo(OrganizationInvoice::class);
    }

    public function session()
    {
        return $this->belongsTo(Session::class);
    }

    // SCRUM-596: on the one line per counsellor a member's retainer is billed for a group paid for once per therapy.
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

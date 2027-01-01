<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrganizationCounsellorCompensation extends Model
{
    use HasFactory;

    protected $table = 'organization_counsellor_compensations';

    protected $fillable = [
        'organization_counsellor_id',
        'set_by_id',
        'type',
        'amount',
        'currency',
        'percentage',
        'basis',
        'negotiated_rate_amount',
        // SCRUM-541 (P8-1): the organisation's share of the counsellor's personal earnings, in basis points (null = none).
        'revenue_share_bps',
        'effective_from',
    ];

    // SCRUM-607: `amount` (fixed terms) and `negotiated_rate_amount` are minor units (pesewas, cents), like every other
    // money column -- typed in major units and converted by CreateOrganizationCounsellorCompensationRequest.
    protected $casts = [
        'amount' => 'integer',
        'percentage' => 'integer',
        'negotiated_rate_amount' => 'integer',
        'revenue_share_bps' => 'integer',
        'effective_from' => 'datetime',
    ];

    public function organizationCounsellor()
    {
        return $this->belongsTo(OrganizationCounsellor::class);
    }

    public function setBy()
    {
        return $this->belongsTo(User::class, 'set_by_id');
    }
}

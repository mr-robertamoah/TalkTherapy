<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrganizationMemberBillingConfig extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_member_id',
        'mode',
        'per',
        'include_group_therapies',
        // SCRUM-595: the most the organisation pays for one member's place in a group (minor units), in that currency.
        // No cap: no group is covered (GroupPlaceCover).
        'group_place_cap_amount',
        'group_place_cap_currency',
        'effective_from',
    ];

    protected $casts = [
        'include_group_therapies' => 'boolean',
        'group_place_cap_amount' => 'integer',
        'effective_from' => 'datetime',
    ];

    public function organizationMember()
    {
        return $this->belongsTo(OrganizationMember::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

// SCRUM-545 (P8-5): one status change of an organisation payout (CounsellorPayoutStatusHistory's shape).
class OrganizationPayoutStatusHistory extends Model
{
    use HasFactory;

    protected $fillable = ['organization_payout_id', 'status', 'source', 'message'];

    public function organizationPayout()
    {
        return $this->belongsTo(OrganizationPayout::class);
    }
}

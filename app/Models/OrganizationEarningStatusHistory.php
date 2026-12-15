<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

// SCRUM-542 (P8-2): one status change of an organisation earning (append-only). actor_id is null for the system.
class OrganizationEarningStatusHistory extends Model
{
    use HasFactory;

    protected $fillable = ['organization_earning_id', 'status', 'source', 'message', 'actor_id'];

    public function organizationEarning()
    {
        return $this->belongsTo(OrganizationEarning::class);
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

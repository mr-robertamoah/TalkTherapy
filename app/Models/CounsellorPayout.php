<?php

namespace App\Models;

use App\Traits\Simulatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CounsellorPayout extends Model
{
    use HasFactory, Simulatable;

    protected $fillable = [
        'counsellor_id', 'initiated_by_id', 'reference', 'transfer_code', 'amount', 'currency', 'status',
    ];

    // send_attempted_at is set only by ProcessCounsellorPayoutJob (forceFill), never mass-assigned.
    protected $casts = [
        'amount' => 'integer',
        'send_attempted_at' => 'datetime',
    ];

    public function counsellor()
    {
        return $this->belongsTo(Counsellor::class);
    }

    public function initiatedBy()
    {
        return $this->belongsTo(User::class, 'initiated_by_id');
    }

    public function earnings()
    {
        return $this->hasMany(CounsellorEarning::class);
    }

    public function statusHistories()
    {
        return $this->hasMany(CounsellorPayoutStatusHistory::class);
    }

    public function scopeWhereReference($query, string $reference)
    {
        return $query->where('reference', $reference);
    }
}

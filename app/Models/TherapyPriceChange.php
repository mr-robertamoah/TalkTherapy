<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// SCRUM-592: one change to a therapy's or group's price -- who made it, when, and the price before and after
// (TherapyPrice::snapshot(): payment type, per, amount, currency, in-person amount). Written only by
// TherapyPrice::recordChange(); never edited.
class TherapyPriceChange extends Model
{
    protected $fillable = ['for_type', 'for_id', 'changed_by_id', 'old', 'new'];

    protected $casts = [
        'old' => 'array',
        'new' => 'array',
    ];

    public function for()
    {
        return $this->morphTo();
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by_id');
    }
}

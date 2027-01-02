<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// SCRUM-624 (SCRUM-593 M6): when a minor last asked their guardians to pay for one thing -- `payable_type` is the pay
// card's subject (PayableSubject: 'therapy', 'group_therapy', 'session'), `payable_id` its id. Written only by
// AskGuardiansToPayAction; read for the ward's "Asked your guardian" state (GetGuardianPaymentAskStateAction) and the
// daily cap; pruned after a week (PruneGuardianPaymentAsksAction); deleted with a closed account.
class GuardianPaymentAsk extends Model
{
    protected $fillable = ['ward_id', 'payable_type', 'payable_id', 'asked_at'];

    protected $casts = [
        'asked_at' => 'datetime',
    ];

    public function ward()
    {
        return $this->belongsTo(User::class, 'ward_id');
    }
}

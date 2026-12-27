<?php

namespace App\Models;

use App\Traits\Simulatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CounsellorPayoutAccount extends Model
{
    use HasFactory, Simulatable;

    protected $fillable = [
        'counsellor_id', 'type', 'bank_code', 'bank_name', 'account_name',
        'masked_account_number', 'recipient_code', 'recipient_fingerprint', 'currency',
    ];

    // SCRUM-553 (security review L2): Paystack's recipient code is for transfers only, and the fingerprint for matching
    // the same account across counsellors and organisations -- never serialised by accident.
    protected $hidden = ['recipient_code', 'recipient_fingerprint'];

    public function counsellor()
    {
        return $this->belongsTo(Counsellor::class);
    }
}

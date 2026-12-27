<?php

namespace App\Models;

use App\Enums\RefundStatusEnum;
use App\Traits\Simulatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Refund extends Model
{
    use HasFactory, Simulatable;

    protected $fillable = [
        'transaction_id', 'request_id', 'requested_by_id', 'reference', 'paystack_refund_id', 'amount', 'currency', 'reason', 'status',
    ];

    // SCRUM-549: stuck_alerted_at is set only by AlertStuckRefundsAction's conditional update -- not fillable.
    protected $casts = [
        'amount' => 'integer',
        'stuck_alerted_at' => 'datetime',
    ];

    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }

    public function request()
    {
        return $this->belongsTo(Request::class);
    }

    public function requestedBy()
    {
        return $this->belongsTo(User::class, 'requested_by_id');
    }

    public function statusHistories()
    {
        return $this->hasMany(RefundStatusHistory::class);
    }

    public function isSuccessful(): bool
    {
        return $this->status === RefundStatusEnum::success->value;
    }

    public function scopeWhereReference($query, string $reference)
    {
        return $query->where('reference', $reference);
    }
}

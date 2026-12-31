<?php

namespace App\Models;

use App\Enums\RefundStatusEnum;
use App\Support\AdminInvolvement;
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

    // SCRUM-589: whether an administrator is too close to this refund to see it in full (the admin failed refunds list):
    // asked by one of their parties, or of a payment involving them (Transaction::involvesAdmin -- the refund request
    // queue's rule).
    public function involvesAdmin(User $admin): bool
    {
        return AdminInvolvement::isParty($admin, User::class, $this->requested_by_id)
            || (bool) $this->transaction?->involvesAdmin($admin);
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

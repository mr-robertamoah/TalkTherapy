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

    // SCRUM-545 (P8-5): one row per earning, for a status change made to many at once (an organisation payout claiming,
    // paying out or releasing its shares). actor_id null for the system.
    public static function recordMany(array $earningIds, string $status, string $source, string $message, ?int $actorId = null): void
    {
        if ($earningIds === []) {
            return;
        }

        $now = now();
        self::query()->insert(array_map(fn (int $id) => [
            'organization_earning_id' => $id,
            'status' => $status,
            'source' => $source,
            'message' => $message,
            'actor_id' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
        ], array_values($earningIds)));
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

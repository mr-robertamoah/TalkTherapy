<?php

namespace App\Models;

use App\Enums\AdminAccountSetupEventActionEnum;
use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;

// SCRUM-574 (SCRUM-573): see the admin_account_setup_events migration. Written only by RecordAccountSetupEventAction.
class AdminAccountSetupEvent extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'action' => AdminAccountSetupEventActionEnum::class,
        'old_dob' => 'date',
        'new_dob' => 'date',
        'created_at' => 'datetime',
    ];

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_user_id')->withTrashed();
    }

    public function subject()
    {
        return $this->belongsTo(User::class, 'subject_user_id')->withTrashed();
    }

    public function related()
    {
        return $this->belongsTo(User::class, 'related_user_id')->withTrashed();
    }
}

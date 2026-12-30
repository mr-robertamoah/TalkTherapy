<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// SCRUM-580 (SCRUM-560 M2): one step in a support message's history -- an administrator marking it handled or
// reopening it (TransitionContactStatusAction); SCRUM-582 adds replies (`body`, and `mail_failed_at` when the email
// could not be sent).
class ContactEvent extends Model
{
    public const UPDATED_AT = null;

    public const HANDLED = 'handled';

    public const REOPENED = 'reopened';

    public const REPLIED = 'replied';

    protected $guarded = ['id'];

    protected $casts = [
        'created_at' => 'datetime',
        'mail_failed_at' => 'datetime',
    ];

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}

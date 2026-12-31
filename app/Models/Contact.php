<?php

namespace App\Models;

use App\Enums\ContactStatusEnum;
use App\Enums\ContactTypeEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

// A "Contact us" message -- SCRUM-580 (SCRUM-560 M2): a support message, read by administrators in the support inbox.
// From a signed-in person (`addedby`, their account; older rows may name a counsellor profile) or a guest (name, email).
class Contact extends Model
{
    use HasFactory;

    // What its reference looks like: SUP-000123 (its id, at least six digits).
    public const REFERENCE_PREFIX = 'SUP-';

    // SCRUM-580: status/handled_* are deliberately not fillable -- only TransitionContactStatusAction changes them; the
    // sender (addedby) and what it is about are associated by CreateContactAction.
    protected $fillable = ['content', 'name', 'email', 'organisation', 'type'];

    protected $casts = [
        'status' => ContactStatusEnum::class,
        'handled_at' => 'datetime',
    ];

    protected $attributes = [
        'status' => ContactStatusEnum::open->value,
    ];

    // The sender's account (a User; a Counsellor on older rows), deleted ones too. Null for a guest.
    public function addedby(): MorphTo
    {
        return $this->morphTo()->withTrashed();
    }

    // SCRUM-580: the therapy, group or session the message is about -- only ever one the sender took part in.
    public function about(): MorphTo
    {
        return $this->morphTo();
    }

    public function events(): HasMany
    {
        return $this->hasMany(ContactEvent::class)->latest('id');
    }

    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by')->withTrashed();
    }

    public function typeEnum(): ?ContactTypeEnum
    {
        return ContactTypeEnum::tryFrom((string) $this->type);
    }

    public function typeLabel(): string
    {
        return $this->typeEnum()?->label() ?? (string) $this->type;
    }

    // What the sender and the administrators call it: SUP-000123.
    public function getReferenceAttribute(): ?string
    {
        return $this->id ? self::formatReference($this->id) : null;
    }

    public static function formatReference(int $id): string
    {
        return self::REFERENCE_PREFIX.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    // The id a typed reference names -- "SUP-000123", "sup-123", "#123" or "123" -- or null.
    public static function idFromReference(string $text): ?int
    {
        if (! preg_match('/^(?:'.preg_quote(self::REFERENCE_PREFIX, '/').'|#)?0*(\d{1,18})$/i', trim($text), $match)) {
            return null;
        }

        return (int) $match[1] ?: null;
    }

    // The account behind the sender (a counsellor profile's own account), or null for a guest.
    public function senderUser(): ?User
    {
        return $this->addedby instanceof Counsellor ? $this->addedby->user : $this->addedby;
    }

    public function isOpen(): bool
    {
        return $this->status === ContactStatusEnum::open;
    }
}

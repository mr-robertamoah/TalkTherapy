<?php

namespace App\Models;

use App\Enums\TherapyStatusEnum;
use App\Support\AdminAuthority;
use App\Traits\Alertable;
use App\Traits\Commentable;
use App\Traits\Likeable;
use App\Traits\Starreable;
use App\Traits\TherapyTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Therapy extends Model
{
    use Alertable,
        Commentable,
        HasFactory,
        Likeable,
        SoftDeletes,
        Starreable,
        TherapyTrait;

    protected $fillable = [
        'session_type', 'payment_type', 'background_story', 'allow_in_person', 'name',
        'public', 'anonymous', 'payment_data', 'status', 'max_sessions', 'counsellor_id',
        'video_consent_mode', 'client_was_minor_at_creation', 'open_to_offers', 'offers_show_story',
        'offers_closed_by_guardian_at',
    ];

    protected $casts = [
        'payment_data' => 'array',
        'client_was_minor_at_creation' => 'boolean',
        // SCRUM-561: started while payments were simulated -- its payments stay simulated (free) for good.
        'payments_simulated_at' => 'datetime',
        'is_help_chat' => 'boolean',
        'open_to_offers' => 'boolean',
        'offers_show_story' => 'boolean',
        'offers_closed_by_guardian_at' => 'datetime',
        // SCRUM-616: when its client chose to pay for it themselves rather than through their organisation's retainer.
        'organization_cover_declined_at' => 'datetime',
    ];

    // SCRUM-500: the client's own settings -- TherapyResource sends them to the client (and the guardian's off switch),
    // never a raw model dump.
    // SCRUM-616: organization_cover_declined_at is the client's own choice -- TherapyResource tells only them.
    protected $hidden = ['open_to_offers', 'offers_show_story', 'offers_closed_by_guardian_at', 'organization_cover_declined_at'];

    // SCRUM-616: its client turned their organisation's retainer cover down for it (DeclineTherapyOrganizationCoverAction)
    // -- they pay for it themselves, and no organisation is billed for it (GetRetainerCoveringOrganizationAction).
    public function organizationCoverDeclined(): bool
    {
        return $this->organization_cover_declined_at !== null;
    }

    public function getIsTherapyAttribute()
    {
        return true;
    }

    public function getIsGroupTherapyAttribute()
    {
        return false;
    }

    public function getTherapyTypeAttribute()
    {
        return 'Therapy';
    }

    public function counsellor()
    {
        // withTrashed: a therapy's counsellor may have since deleted their account (which
        // soft-deletes the Counsellor too) -- isParticipant()/notifications/etc. below all
        // assume this relation resolves rather than crashing on a null counsellor.
        return $this->belongsTo(Counsellor::class)->withTrashed();
    }

    // TT-3.1e-a/SCRUM-280: PER_THERAPY-scoped video consent grants for this therapy -- a
    // PER_SESSION grant lives on the Session's own morphMany instead (see Session model).
    public function videoConsents()
    {
        return $this->morphMany(VideoConsent::class, 'consentable');
    }

    public function isParticipant(User $user)
    {
        // Null-safe: a deleted client used to 500 here -- now on every alert request (SCRUM-352).
        if ($this->addedby?->is($user)) {
            return true;
        }

        if (! $this->counsellor?->user) {
            return false;
        }

        return $this->counsellor->user->is($user);
    }

    // SCRUM-368: an individual therapy's payment and refund status is the client's own payment --
    // shown to the client, the therapy's counsellor and administrators, never to someone browsing
    // a public therapy (GroupTherapy::showsPaymentStatusTo is the group counterpart).
    // Remembered per viewer on this instance: a session list shares one parent therapy.
    private array $showsPaymentStatusCache = [];

    public function showsPaymentStatusTo(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $this->showsPaymentStatusCache[$user->id] ??= $this->isParticipant($user) || AdminAuthority::over($user, $this);
    }

    // SCRUM-442: where an in-person session meets -- only for the client, the counsellor and administrators,
    // never a guest or anyone else reading a public therapy's sessions. Remembered per viewer, as above.
    private array $showsSessionLocationCache = [];

    public function showsSessionLocationTo(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $this->showsSessionLocationCache[$user->id] ??= AdminAuthority::over($user, $this) || $this->isParticipant($user);
    }

    public function isNotParticipant(User $user)
    {
        return ! $this->isParticipant($user);
    }

    // SCRUM-379: the one masking rule for a 1:1 therapy (TherapyTrait::displayNameOf() and
    // addedByUserIsMaskedFor() use it). Only the client can be anonymous; the counsellor never is.
    // A Therapy is only ever created by its client (CreateTherapyAction), so `addedby` is a User.
    public function isMaskedToOthers(User $subject): bool
    {
        return (bool) $this->anonymous && $this->addedby_type === User::class && $this->isUser($subject);
    }

    // SCRUM-332/379: an anonymous 1:1 client keeps their camera -- the counsellor is the only other
    // person in the call. GroupTherapy::allowsCameraFor() is the rule that withholds it.
    // SCRUM-33: a quick help chat is audio only, for everyone in it.
    public function allowsCameraFor(User $user): bool
    {
        return ! $this->is_help_chat;
    }

    public function helpRequest()
    {
        return $this->hasOne(HelpRequest::class);
    }

    // SCRUM-33: the private therapy a quick help chat runs in (CreateHelpChatAction).
    public function isHelpChat(): bool
    {
        return (bool) $this->is_help_chat;
    }

    // SCRUM-33: every list and count of therapies leaves quick help chats out -- they are seen only
    // through the help chat itself.
    public function scopeWithoutHelpChats($query)
    {
        return $query->where($this->qualifyColumn('is_help_chat'), false);
    }

    public function scopeWhereCounsellor($query, Counsellor $counsellor)
    {
        return $query->where(function ($query) use ($counsellor) {
            $query->where('counsellor_id', $counsellor->id);
        });
    }

    public function scopeWhereNotCounsellor($query, Counsellor $counsellor)
    {
        return $query->where(function ($query) use ($counsellor) {
            $query->whereNot('counsellor_id', $counsellor->id);
        });
    }

    // SCRUM-392 (from TherapyService): public therapies $user isn't part of -- not their own, not one
    // they counsel. NOT an access check (it hides a viewer's own therapy from them); for the public
    // lists only. Grouped as a whole, so a caller's orWhere can't reach past it to private rows.
    public function scopePublicForOutsider($query, ?User $user)
    {
        return $query->where(fn ($query) => $query
            ->wherePublic()
            ->withoutHelpChats()
            ->when($user, fn ($query) => $query->whereNot(fn ($query) => $query
                ->where('addedby_type', User::class)
                ->where('addedby_id', $user->id)))
            ->when($user?->counsellor, fn ($query) => $query->where(fn ($query) => $query
                ->whereNull('counsellor_id')
                ->orWhere('counsellor_id', '!=', $user->counsellor->id))));
    }

    // SCRUM-500 (TT-4.43b): the one rule for "may a counsellor offer to help this therapy" -- the offer endpoint
    // (EnsureCanSendTherapyAssistanceRequestAction, and again under the therapy lock in TherapyService), the card's
    // "Offer to help" (ResolveTherapyCardStateAction) and, in SQL, scopeOpenToOffersFor(). The therapy's side is
    // acceptsOffers(); then the counsellor isn't its client nor one of the client's guardians (review I3: a conflict of
    // interest), may take on clients now (verified, not suspended), and a minor client has an actual active guardian
    // (review I1, the user's rule: User::lacksGuardianCover() -- a safeguarding exception doesn't stand in here, unlike
    // the SCRUM-288 pause). No query for an adult client once the client and the counsellor's user are loaded; a minor's
    // cover, the counsellor's suspension and their wards are memoised on those models (a list primes the cover:
    // User::primeGuardianCover()). $fresh re-reads the client's cover as a locking read (under the therapy lock).
    public function acceptsOffersFrom(Counsellor $counsellor, bool $fresh = false): bool
    {
        if (! $this->acceptsOffers()) {
            return false;
        }

        $client = $this->addedby;

        return $client instanceof User
            && (int) $client->id !== (int) $counsellor->user_id
            && $counsellor->mayTakeOnClients()
            && ! ($counsellor->user?->wardIds()->contains((int) $client->id) ?? false)
            && ! $client->lacksGuardianCover($fresh);
    }

    // SCRUM-500: the therapy's own state -- public, or private and open to offers; not a help chat; no counsellor yet;
    // not ended; and (the user's decision D7) not blocked by a minor client's guardian, public or not -- a blocked public
    // therapy stays viewable but takes no offers. Attributes and the client (preloaded on lists; isAdult() reads the
    // date of birth). A change from true to false closes pending offers (CloseOpenOffersOnTherapyAction).
    public function acceptsOffers(): bool
    {
        return ($this->public || $this->open_to_offers)
            && ! $this->isHelpChat()
            && is_null($this->counsellor_id)
            && $this->status !== TherapyStatusEnum::ended->value
            && ! $this->offersBlockedByGuardian();
    }

    // SCRUM-500 (review): open to offers in a way that matters -- private, open, not a help chat. The guardian notice is
    // sent when this becomes true (or the story is turned on while it is), not when a public therapy stores the flag.
    public function isPrivatelyOpenToOffers(): bool
    {
        return ! $this->public && $this->open_to_offers && ! $this->isHelpChat();
    }

    // SCRUM-500 (review, the user's decision D6): a minor client's guardian turned offers off, and only the guardian can
    // lift it. It counts only while the client is a minor.
    public function offersBlockedByGuardian(): bool
    {
        return ! is_null($this->offers_closed_by_guardian_at)
            && $this->addedby instanceof User
            && ! $this->addedby->isAdult();
    }

    // SCRUM-500: the private therapies $counsellor may offer to help (the SCRUM-501 list) -- acceptsOffersFrom() in
    // SQL, for private, open ones only (public ones are publicForOutsider()). Nothing while the counsellor may not take
    // on clients. The client has guardian cover as lacksGuardianCover() reads it: an adult (User::scopeWhereAdult) or
    // an active guardianship (Guardianship::scopeActive()); SCRUM-589: being an administrator doesn't count. Not the
    // counsellor's own therapy, nor a ward's of theirs (any guardianship, as wardIds()). Grouped, so a caller's
    // orWhere can't reach past it.
    public function scopeOpenToOffersFor($query, Counsellor $counsellor)
    {
        if (! $counsellor->mayTakeOnClients()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(fn ($query) => $query
            ->where($this->qualifyColumn('public'), false)
            ->where($this->qualifyColumn('open_to_offers'), true)
            ->withoutHelpChats()
            ->whereNull($this->qualifyColumn('counsellor_id'))
            ->where($this->qualifyColumn('status'), '!=', TherapyStatusEnum::ended->value)
            // D7: not blocked by the guardian (the marker counts only while the client is a minor).
            ->where(fn ($query) => $query
                ->whereNull($this->qualifyColumn('offers_closed_by_guardian_at'))
                ->orWhereHasMorph('addedby', [User::class], fn ($query) => $query->whereAdult()))
            ->whereHasMorph('addedby', [User::class], fn ($query) => $query
                ->whereKeyNot($counsellor->user_id)
                ->whereDoesntHave('guardians', fn ($query) => $query->where('guardianship.guardian_id', $counsellor->user_id))
                ->where(fn ($query) => $query
                    ->whereAdult()
                    ->orWhereHas('guardians', fn ($query) => $query->active()))));
    }

    public function scopeWhereHasNoCounsellor($query)
    {
        return $query
            ->where(function ($query) {
                $query->where('counsellor_id', null);
            });
    }

    public function scopeWhereUser($query, User $user)
    {
        return $query->where(function ($query) use ($user) {
            $query
                ->where('addedby_id', $user->id)
                ->where('addedby_type', $user::class);
        });
    }

    public function scopeWhereNotUser($query, User $user)
    {
        return $query->where(function ($query) use ($user) {
            $query
                ->whereNot('addedby_id', $user->id)
                ->where('addedby_type', $user::class);
        });
    }

    public function scopeWhereParticipant($query, User $user)
    {
        return $query
            ->whereAddedby($user)
            ->when($user->counsellor, function ($query) use ($user) {
                $query->orWhere(function ($query) use ($user) {
                    $query->whereCounsellor($user->counsellor);
                });
            });
    }

    public function hasAssistance()
    {
        return $this->counsellor()->exists();
    }

    public function doesNotHaveAssistance()
    {
        return ! $this->hasAssistance();
    }

    public function isUser(User $user)
    {
        // Null-safe: a deleted client used to make callers 500 (security review, SCRUM-350).
        return (bool) $this->addedby?->is($user);
    }

    public function getUsers()
    {
        $users = collect();
        if ($this->addedby_type == User::class) {
            $users->push($this->addedby);
        }

        if ($this->counsellor) {
            $users->push($this->counsellor->user);
        }

        // TT-4.10b/SCRUM-291: was `! $this->addedby->isAdult()` -- prefers the stable
        // client_was_minor_at_creation snapshot (TT-4.10a) over a live re-check, closing the
        // self-editable-dob bypass SCRUM-287 found.
        //
        // Also fixes a pre-existing bug surfaced while writing this ticket's own regression
        // tests: Collection::merge() returns a NEW collection rather than mutating in place, so
        // the bare `$users->merge(...)` below silently discarded its result -- a minor client's
        // guardians were never actually being added to this list at all, regardless of the
        // isAdult() check this replaces. GroupTherapy's own identical method already reassigns
        // correctly (`$users = $users->merge(...)`); this brings Therapy in line with it.
        // SCRUM-609: only the client's guardians that count, and only while the client is a minor.
        $users = $users->merge($this->minorClientGuardians());

        return $users;
    }

    public function scopeWhereWard($query, $user)
    {
        return $query->whereHas('guardians', function ($query) use ($user) {
            $query->where('ward_id', $user->id);
        });
    }

    public function scopeWhereIsParticipant($query, $user)
    {
        return $query
            ->where(function ($query) use ($user) {
                $query
                    ->where('addedby_type', $user::class)
                    ->where('addedby_id', $user->id);
            })
            ->when($user->counsellor, function ($query) use ($user) {
                $query->orWhere(function ($query) use ($user) {
                    $query->where('counsellor_id', $user->counsellor->id);
                });
            });
    }

    public function getOtherUsers(User $user)
    {
        $users = collect();
        if ($this->addedby_type == User::class && $this->addedby_id !== $user->id) {
            $users->push($this->addedby);
        }

        if (! $this->counsellor->user->is($user)) {
            $users->push($this->counsellor->user);
        }

        // TT-4.10b/SCRUM-291: was `! $this->addedby->isAdult()` -- see getUsers()'s identical
        // comment above (including the pre-existing missing-reassignment bug fix).
        // SCRUM-609: only the client's guardians that count, and only while the client is a minor.
        $users = $users->merge($this->minorClientGuardians()->reject(fn (User $guardian) => $guardian->is($user)));

        return $users;
    }

    public function isCounsellor(Counsellor $counsellor)
    {
        return (bool) $this->counsellor?->is($counsellor);
    }
}

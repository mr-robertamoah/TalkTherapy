<?php

namespace App\Models;

use App\Enums\ConstantsEnum;
use App\Enums\CounsellorVerificationEventEnum;
use App\Enums\CounsellorVerificationStateEnum;
use App\Enums\FileTagEnum;
use App\Enums\HelpRequestStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Support\CounsellorVerification;
use App\Traits\HasGuardedDatabaseNotifications;
use App\Traits\HasTaggedFiles;
use App\Traits\Likeable;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;

class Counsellor extends Model
{
    use HasFactory, HasTaggedFiles,
        Likeable, Notifiable, SoftDeletes;
    use HasGuardedDatabaseNotifications {
        HasGuardedDatabaseNotifications::notifications insteadof Notifiable;
    }

    protected $fillable = [
        'name',
        'about',
        'email_verified_at',
        'avatar_id',
        'cover_id',
        'profession_id',
        'contact_visible',
        'email',
        'phone',
    ];

    // SCRUM-389: verified_at isn't fillable -- only ApplyCounsellorVerificationAction verifies anyone
    // (with an end date and an audit row). Factories and `db:seed` run unguarded.
    protected $casts = [
        'email_verified_at' => 'datetime',
        'verified_at' => 'datetime',
        'verification_expires_at' => 'datetime',
        'urgent_help_available_until' => 'datetime',
        'verification_revoked_at' => 'datetime',
    ];

    public function routeNotificationForMail()
    {
        return [
            $this->email => $this->getName(),
        ];
    }

    public function routeNotificationForBroadcast()
    {
        return new PrivateChannel("counsellors.{$this->id}");
    }

    public function getFreeTherapiesCountAttribute()
    {
        return $this->therapies()->withoutHelpChats()
            ->where('payment_type', TherapyPaymentTypeEnum::free->value)
            ->count();
    }

    public function getPaidTherapiesCountAttribute()
    {
        return $this->therapies()->withoutHelpChats()
            ->where('payment_type', TherapyPaymentTypeEnum::paid->value)
            ->count();
    }

    public function getFreeGroupTherapiesCountAttribute()
    {
        return 0; // TODO
    }

    public function getPaidGroupTherapiesCountAttribute()
    {
        return 0; // TODO
    }

    public function getOnlineSessionsHeldCountAttribute()
    {
        return $this->addedSessions()->whereOnline()->whereHeld()->count();
    }

    public function addedLinks()
    {
        return $this->morphMany(Link::class, 'addedby');
    }

    public function discussions()
    {
        return $this->belongsToMany(Discussion::class, 'counsellor_discussion', 'counsellor_id', 'discussion_id')
            ->withTimestamps();
    }

    public function getInPersonSessionsCountAttribute()
    {
        return $this->addedSessions()->whereInPerson()->count();
    }

    public function getGroupTherapiesCountAttribute()
    {
        return $this->groupTherapies()->count();
    }

    public function getHeldSessionsCountAttribute()
    {
        return $this->addedSessions()->withoutHelpChats()->whereHeld()->count();
    }

    public function getSessionsCountAttribute()
    {
        return $this->addedSessions()->withoutHelpChats()->count();
    }

    public function getTherapiesCountAttribute()
    {
        return $this->therapies()->withoutHelpChats()->count();
    }

    public function getAllTherapiesCountAttribute()
    {
        return $this->therapiesCount + $this->groupTherapiesCount;
    }

    public function hasNationalIdentification()
    {
        return $this->licensesFor()
            ->where(function ($query) {
                $query
                    ->where('for_id', $this->id)
                    ->where('for_type', $this::class);
            })
            ->whereHas('licensingAuthority', function ($query) {
                $query->where('name', ConstantsEnum::nationalId->value);
            })
            ->where('validated', true)
            ->exists();
    }

    public function licensesFor()
    {
        return $this->morphMany(License::class, 'for');
    }

    public function getName()
    {
        return $this->name
            ? $this->name
            : $this->user->name;
    }

    public function groupTherapies()
    {
        return $this->belongsToMany(GroupTherapy::class, 'counsellor_group_therapy', 'counsellor_id', 'group_therapy_id')
            ->withPivot(['state'])
            ->withTimestamps();
    }

    public function therapies()
    {
        return $this->hasMany(Therapy::class);
    }

    public function sentMessages()
    {
        return $this->morphMany(Message::class, 'from');
    }

    public function receivedMessages()
    {
        return $this->morphMany(Message::class, 'to');
    }

    public function sentRequests()
    {
        return $this->morphMany(Request::class, 'from');
    }

    public function receivedRequests()
    {
        return $this->morphMany(Request::class, 'to');
    }

    public function requests()
    {
        return $this->morphMany(Request::class, 'for');
    }

    public function organizationCounsellors()
    {
        return $this->hasMany(OrganizationCounsellor::class);
    }

    // SCRUM-154 (TT-7.2b): informational/display-only preferred pricing -- never read by
    // app/Actions/Transaction/ (see GetPayableAmountAction's own guardrail comment).
    public function pricings()
    {
        return $this->hasMany(CounsellorPricing::class);
    }

    public function hasPendingCounsellorVerificationRequest()
    {
        return $this->sentRequests()
            ->where('type', RequestTypeEnum::counsellor->value)
            ->where('status', RequestStatusEnum::pending->value)
            ->exists();
    }

    public function addedDiscussions()
    {
        return $this->morphMany(Discussion::class, 'addedby');
    }

    // SCRUM-31: the verification history (admins only; CounsellorVerificationEventsResource).
    public function verificationEvents()
    {
        return $this->hasMany(CounsellorVerificationEvent::class);
    }

    // SCRUM-576: the latest revocation on record (with who revoked it) -- what "Verify now" shows before a super
    // administrator lifts one, and whom it tells. Null when there is none.
    public function latestRevocation(): ?CounsellorVerificationEvent
    {
        return $this->verificationEvents()
            ->where('event', CounsellorVerificationEventEnum::revoked->value)
            ->with('actor')
            ->latest('id')
            ->first();
    }

    public function addedLanguages()
    {
        return $this->morphMany(Language::class, 'addedby');
    }

    public function addedReligions()
    {
        return $this->morphMany(Religion::class, 'addedby');
    }

    public function addedLicensingAuthorities()
    {
        return $this->morphMany(LicensingAuthority::class, 'addedby');
    }

    public function addedTherapyCases()
    {
        return $this->morphMany(TherapyCase::class, 'addedby');
    }

    public function addedProfessions()
    {
        return $this->morphMany(Profession::class, 'addedby');
    }

    public function addedSessions()
    {
        return $this->morphMany(Session::class, 'addedby');
    }

    public function hasPendingSessions()
    {
        // SCRUM-134: the three OR'd conditions must be grouped in one outer where() -- otherwise
        // only wherePending() stays scoped to this counsellor's addedSessions(), and the trailing
        // orWhere()s break out to match ANY session in the whole table (the same
        // where()->orWhere() footgun already fixed elsewhere as SCRUM-129/139). Found here because
        // it silently blocked EnsureCanDeleteCounsellorAction's deletion flow for every counsellor
        // as soon as any session anywhere was upcoming.
        return $this->addedSessions()
            ->where(function ($query) {
                $query->wherePending()
                    ->orWhere(function ($query) {
                        $query->whereStartsInTheFuture();
                    })
                    ->orWhere(function ($query) {
                        $query->whereAboutToStart();
                    });
            })
            ->exists();
    }

    // SCRUM-30/31: where their platform verification stands -- from columns only, so a list of
    // counsellors needs no query each. Verified means accepted by an administrator, not ended
    // (verification_expires_at) and not revoked. A verified_at without an end date is a row the
    // backfill or a factory didn't reach: treated as ended, the cautious reading.
    public function verificationState(): CounsellorVerificationStateEnum
    {
        return match (true) {
            ! is_null($this->verification_revoked_at) => CounsellorVerificationStateEnum::revoked,
            is_null($this->verified_at) => CounsellorVerificationStateEnum::unverified,
            is_null($this->verification_expires_at) || $this->verification_expires_at->isPast() => CounsellorVerificationStateEnum::lapsed,
            default => CounsellorVerificationStateEnum::verified,
        };
    }

    // SCRUM-31: CURRENTLY verified -- every caller gates new work (taking on clients, joining a group,
    // posting, a first payout destination, an organisation link). Work already under way never asks.
    // For "was ever verified", wasEverVerified().
    public function isVerified(): bool
    {
        return $this->verificationState() === CounsellorVerificationStateEnum::verified;
    }

    // SCRUM-500: may take on a new client right now -- currently verified (EnsureCounsellorMayTakeOnClientsAction) and
    // not suspended (EnsureCanActAsCounsellorAction). The yes/no those two refuse with their own messages; used where
    // only the answer matters (Therapy::acceptsOffersFrom(), the card state). The suspension is memoised on the user.
    // SCRUM-576 (user decision B): and not still waiting to set up their account from an administrator's invite.
    public function mayTakeOnClients(): bool
    {
        return $this->isVerified() && ! $this->isSuspended() && ! $this->isAwaitingInvite();
    }

    // SCRUM-576 (user decision B, 2026-12-30): a counsellor a super administrator added whose owner hasn't set a password
    // from the invite yet (User::awaitingInvite()). They stay verified, but take on no new clients until they have.
    public function isAwaitingInvite(): bool
    {
        return (bool) $this->user?->awaitingInvite();
    }

    public function isNotVerified(): bool
    {
        return ! $this->isVerified();
    }

    public function wasEverVerified(): bool
    {
        return ! is_null($this->verified_at);
    }

    public function scopeWhereCurrentlyVerified($query)
    {
        return $query->whereNotNull('verified_at')
            ->whereNull('verification_revoked_at')
            ->where('verification_expires_at', '>', now());
    }

    // Currently verified, and ending within $days.
    public function scopeWhereVerificationEndingWithin($query, int $days)
    {
        return $query->whereCurrentlyVerified()->where('verification_expires_at', '<=', now()->addDays($days));
    }

    // Due to re-verify: ending within the renewal window, and not asked to yet (the reminders and
    // the admins' renewals count).
    public function scopeWhereRenewalDue($query)
    {
        return $query->whereVerificationEndingWithin(CounsellorVerification::renewalWindowDays())
            ->whereDoesntHave('sentRequests', fn ($query) => $query->where('type', RequestTypeEnum::counsellor->value)->wherePending());
    }

    // Was verified, and isn't now: ended or revoked (verificationState()'s lapsed and revoked).
    public function scopeWhereVerificationNotCurrent($query)
    {
        return $query->whereNotNull('verified_at')->where(fn ($query) => $query
            ->whereNotNull('verification_revoked_at')
            ->orWhereNull('verification_expires_at')
            ->orWhere('verification_expires_at', '<=', now()));
    }

    // TT-7.6a/SCRUM-225: null until the counsellor onboards a payout destination
    // (CreateCounsellorPayoutDestinationAction) -- deliberately not eager-loaded everywhere,
    // since this is only ever relevant to the counsellor's own payout flow, not general display.
    public function payoutAccount()
    {
        return $this->hasOne(CounsellorPayoutAccount::class);
    }

    // TT-7.6d/SCRUM-228: read side for the counsellor's own payout screen.
    public function earnings()
    {
        return $this->hasMany(CounsellorEarning::class);
    }

    public function payouts()
    {
        return $this->hasMany(CounsellorPayout::class);
    }

    // TT-7.11d1/SCRUM-473: the months a super administrator decided about them (approved or skipped).
    public function recognitions(): HasMany
    {
        return $this->hasMany(CounsellorRecognition::class);
    }

    public function addedPosts()
    {
        return $this->morphMany(Post::class, 'addedby');
    }

    public function addedContacts()
    {
        return $this->morphMany(Contact::class, 'addedby');
    }

    public function addedTestimonials()
    {
        return $this->morphMany(Testimonial::class, 'addedby');
    }

    public function hasTestimonial()
    {
        return $this->addedTestimonials()->exists();
    }

    public function doesNotHaveTestimonial()
    {
        return ! $this->hasTestimonial();
    }

    public function addedReports()
    {
        return $this->morphMany(Report::class, 'addedby');
    }

    public function starred()
    {
        return $this->morphMany(Star::class, 'starredby');
    }

    public function stars()
    {
        return $this->morphMany(Star::class, 'starred');
    }

    public function user()
    {
        // withTrashed: a counsellor's user may have deleted their account -- see
        // Therapy::counsellor() for why callers need this to resolve rather than crash.
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function cases(): MorphToMany
    {
        return $this
            ->morphToMany(TherapyCase::class, 'caseable', 'caseables', relatedPivotKey: 'case_id')
            ->withTimestamps();
    }

    public function languages(): MorphToMany
    {
        return $this
            ->morphToMany(Language::class, 'languageable', 'languageables')
            ->withTimestamps();
    }

    public function religions(): MorphToMany
    {
        return $this
            ->morphToMany(Religion::class, 'religionable', 'religionables')
            ->withTimestamps();
    }

    public function addedFiles()
    {
        return $this->morphMany(File::class, 'addedby');
    }

    public function addedGroupTherapies()
    {
        return $this->morphMany(GroupTherapy::class, 'addedby');
    }

    public function profession()
    {
        return $this->belongsTo(Profession::class);
    }

    // SCRUM-182/TT-10.2: migrated off the avatar_id/cover_id FK columns onto the shared, tagged
    // fileables pivot (see TT-10.1). withPivotValue (rather than a plain wherePivot) also makes
    // attach()/sync() auto-populate the tag column on write, not just filter reads -- note this is
    // NOT the same as the similarly-named wherePivotValue(), which doesn't exist on this relation
    // and is silently absorbed by Eloquent's dynamic-where-clause magic instead of erroring.
    public function avatarFile(): MorphToMany
    {
        return $this->taggedFile(FileTagEnum::avatar);
    }

    public function coverFile(): MorphToMany
    {
        return $this->taggedFile(FileTagEnum::cover);
    }

    // Accessors, not the relation methods themselves, are what CounsellorResource and the rest of
    // the app read ($counsellor->avatar / ->cover) -- a MorphToMany is always collection-returning,
    // so this preserves the pre-existing File|null contract without touching any consumer.
    public function getAvatarAttribute(): ?File
    {
        return $this->avatarFile->first();
    }

    public function getCoverAttribute(): ?File
    {
        return $this->coverFile->first();
    }

    public function engagesAUserInTherapy()
    {
        return $this->therapies()->exists();
    }

    public function hasNotEngagedAUserInTherapy()
    {
        return ! $this->engagesAUserInTherapy();
    }

    public function hasHeldATherapySession()
    {
        return $this->addedSessions()
            ->whereHeld()
            ->exists();
    }

    public function hasNotHeldATherapySession()
    {
        return ! $this->hasHeldATherapySession();
    }

    public function scopeWhereName($query, $name)
    {
        // Grouped, and wildcards matched literally (SCRUM-363).
        return $query->where(fn ($query) => $query
            ->whereContains('name', $name)
            ->orWhereHas('user', fn ($query) => $query->whereContains(['username', 'firstName', 'lastName', 'otherNames'], $name)));
    }

    public function scopeWhereDiscussion($query, Discussion $discussion)
    {
        return $query
            ->whereHas('discussions', function ($query) use ($discussion) {
                $query
                    ->where('discussion_id', $discussion->id);
            });
    }

    // SCRUM-359: counsellors who may be offered to clients -- not suspended, in either scope.
    // SCRUM-33: who is rung for an "I need help now" -- switched on (and not lapsed), currently
    // verified, not suspended, their account still here, and not already in a live help chat.
    public function scopeAvailableForUrgentHelp($query)
    {
        return $query->where('urgent_help_available_until', '>', now())->ableToTakeUrgentHelp();
    }

    // SCRUM-33 (TT-4.4b review): the one rule for who can take an urgent help chat at all (on call or
    // not) -- currently verified, not suspended, their account still here, not already in a help chat.
    public function scopeAbleToTakeUrgentHelp($query)
    {
        return $query->whereCurrentlyVerified()
            ->whereNotSuspended()
            ->whereHas('user')
            ->whereDoesntHave('helpRequests', fn ($query) => $query->where('status', HelpRequestStatusEnum::connected->value));
    }

    // ...and for this request: never the person asking, nor one of their guardians.
    public function scopeMayHelpWith($query, HelpRequest $request)
    {
        return $query->where('user_id', '!=', $request->user_id)
            ->whereNotIn('user_id', Guardianship::query()->select('guardian_id')->where('ward_id', $request->user_id));
    }

    public function isAvailableForUrgentHelp(): bool
    {
        return (bool) $this->urgent_help_available_until?->isFuture();
    }

    public function helpRequests(): HasMany
    {
        return $this->hasMany(HelpRequest::class);
    }

    public function scopeWhereNotSuspended($query)
    {
        return $query->whereDoesntHave('user.suspensions', fn ($q) => $q->active());
    }

    public function isSuspended(): bool
    {
        return (bool) $this->user?->isSuspendedAsCounsellor();
    }

    // TT-7.11d2/SCRUM-474: could be recognised now, open reports aside (those need a pass over the reports --
    // GetCounsellorIdsWithOpenReportsAction): currently verified, not suspended, and neither the profile (the default
    // scope) nor its account deleted. Shared by GetRecognitionEligibleCounsellorIdsAction and the admin search.
    public function scopeWhereRecognisableNow($query)
    {
        return $query
            ->whereCurrentlyVerified()
            ->whereNotSuspended()
            ->whereHas('user', fn ($query) => $query->whereNull('users.deleted_at'));
    }

    public function scopeWhereNotUser($query, $user)
    {
        return $query->where(function ($query) use ($user) {
            $query
                ->whereNot('user_id', $user->id);
        });
    }

    // The to/from alternation must be grouped -- `->whereTo($this)->orWhereFrom($this)`
    // un-grouped makes orWhereFrom() a top-level OR, unscoped from `wherePending()`/
    // `whereFor($model)`, so it would match ANY request this counsellor has ever sent
    // (any status, any target), not just a pending one for this specific model.
    public function hasPendingRequestFor(Model $model)
    {
        return (bool) Request::query()
            ->wherePending()
            ->whereFor($model)
            ->where(function ($query) {
                $query->whereTo($this)->orWhereFrom($this);
            })
            ->count();
    }

    public function doesNotHavePendingRequestFor(Model $model)
    {
        return ! $this->hasPendingRequestFor($model);
    }

    // SCRUM-499 (TT-4.43a): whether this counsellor has been invited, and not yet answered, to help with $model (a
    // Therapy or GroupTherapy) -- a pending assistance request sent TO them by its client or creator. Their own
    // offers to help never count (hasPendingRequestFor() counts both directions).
    public function hasPendingInvitationFor(Model $model): bool
    {
        return Request::query()
            ->wherePending()
            ->whereFor($model)
            ->whereIn('type', Request::ASSISTANCE_TYPES)
            ->whereTo($this)
            ->exists();
    }
}

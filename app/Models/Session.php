<?php

namespace App\Models;

use App\Enums\SessionEndReviewStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Traits\Starreable;
use App\Traits\Timeable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class Session extends Model
{
    use HasFactory,
        SoftDeletes,
        Starreable,
        Timeable;

    // SCRUM-442 (security review): never on the wire from a raw model -- only through SessionResource, which shows
    // the place to the therapy's own participants and administrators (showsLocationTo()).
    // SCRUM-491 (security re-check): recording_status_version is bookkeeping for the recording broadcasts; the join
    // payload reads it explicitly (SessionRecording::publicStateForSession), so it never goes out with a session.
    protected $hidden = ['latitude', 'longitude', 'landmark', 'recording_status_version'];

    protected $fillable = [
        'name', 'about', 'start_time', 'end_time', 'ended_at', 'payment_type',
        'type', 'status', 'longitude', 'latitude', 'landmark', 'therapy_id',
        'updatedby_type', 'updatedby_id',
        // SCRUM-558: when its end was asked for, its one reminder, and the platform's confirmation.
        'end_requested_at', 'end_reminded_at', 'end_auto_confirmed_at',
    ];

    // SCRUM-73: updatedby_anonymous is a snapshot set with updatedby (ChangeSessionStatusAction) --
    // deliberately not fillable.
    protected $casts = [
        'end_time' => 'datetime',
        'start_time' => 'datetime',
        'ended_at' => 'datetime',
        'end_requested_at' => 'datetime',
        'end_reminded_at' => 'datetime',
        'end_auto_confirmed_at' => 'datetime',
        'updatedby_anonymous' => 'boolean',
        'is_help_chat' => 'boolean',
    ];

    protected static function booted(): void
    {
        // SCRUM-558 (M5 review): a session deleted (soft or for good -- a hard delete would only clear the review's
        // session_id) takes its open end review out of the administrators' queue: closed undecided (superseded). A
        // backstop only: SessionService::deleteSession refuses while a review is open. Model events don't fire for a
        // query-builder delete (Session::query()->...->delete()), so any such bulk delete must call
        // SessionEndReview::closeOpenFor() for each session itself.
        static::deleting(fn (Session $session) => SessionEndReview::closeOpenFor($session->id));
    }

    // SCRUM-558: its end reviews (an administrator deciding whether it was held).
    public function endReviews()
    {
        return $this->hasMany(SessionEndReview::class);
    }

    // SCRUM-558: who hears what happened to this session's end -- its client and counsellor (a group's active counsellors,
    // user creator and current members: GroupTherapy::sessionParticipants()), and the guardians of a minor client or
    // member through a guardianship that counts (SCRUM-288, Guardianship::active). Null-safe for a client or counsellor
    // whose account is gone. M5 review: a client who is a minor paused for a missing guardian is left out in a one-to-one
    // therapy as in a group (GroupTherapy::sessionClients) -- the pause stops everything they do and hear in it, and
    // such a session goes to an administrator anyway (cannot_proceed). $except: leave that person out (whoever asked,
    // for a reminder to the other side).
    public function peopleToldAboutItsEnd(?User $except = null): Collection
    {
        $for = $this->for;

        if ($for instanceof Therapy) {
            $client = $for->addedby instanceof User && ! $for->addedby->trashed() ? $for->addedby : null;
            $paused = $client && ! $client->isAdult() && $client->isPausedForMissingGuardian();
            $clients = collect([$paused ? null : $client])->filter();
            $people = $clients->merge([$for->counsellor?->user]);
        } elseif ($for instanceof GroupTherapy) {
            $clients = $for->sessionClients();
            $people = $for->sessionParticipants();
        } else {
            return collect();
        }

        $minors = $clients->reject(fn (User $client) => $client->isAdult())->pluck('id')->all();
        $guardians = $minors === [] ? collect() : User::query()
            ->whereHas('wards', fn ($query) => $query->whereIn('ward_id', $minors)->active())
            ->get();

        return $people->merge($guardians)
            ->filter(fn ($person) => $person instanceof User && ! $person->trashed())
            ->reject(fn (User $person) => $except && $person->is($except))
            ->unique('id')
            ->values();
    }

    // SCRUM-558 (M5 review): its open end review, if any -- one query for a page's several questions (endDeadline,
    // viewerMayDispute, endInReview, mayConfirm). A check under the session's lock asks endReviews() fresh instead.
    public function openEndReview()
    {
        return $this->hasOne(SessionEndReview::class)->where('status', SessionEndReviewStatusEnum::open->value);
    }

    public function hasOpenEndReview(): bool
    {
        return $this->getRelationValue('openEndReview') !== null;
    }

    // SCRUM-558: when the platform confirms the end waiting on this session (HELD_CONFIRMATION) if nobody does first --
    // end_requested_at plus the window (limits.session_end_auto_confirm_hours). Null when nothing waits, or no request
    // time was recorded (the job gives such a session a fresh window, or a review), while an administrator is deciding
    // it (an open review), or while automatic confirmation is switched off (limits.session_end_auto_confirm_enabled).
    public function endDeadline(): ?CarbonInterface
    {
        // Nothing to say while the switch is off, or an administrator is deciding it.
        if ($this->status !== SessionStatusEnum::held_confirmation->value || ! $this->end_requested_at
            || ! config('limits.session_end_auto_confirm_enabled') || $this->hasOpenEndReview()) {
            return null;
        }

        return $this->end_requested_at->copy()->addHours((int) config('limits.session_end_auto_confirm_hours'));
    }

    // SCRUM-33: calendars and session lists leave a quick help chat's session out.
    public function scopeWithoutHelpChats($query)
    {
        return $query->where($this->qualifyColumn('is_help_chat'), false);
    }

    public function therapy()
    {
        return $this->for_type == Therapy::class
            ? $this->for
            : null;
    }

    public function isForTherapy()
    {
        return $this->for::class == Therapy::class;
    }

    public function groupTherapy()
    {
        return $this->for_type == GroupTherapy::class
            ? $this->for
            : null;
    }

    public function for()
    {
        return $this->morphTo();
    }

    public function topics()
    {
        return $this->belongsToMany(TherapyTopic::class, 'therapy_topic_session')
            ->withTimestamps();
    }

    public function therapyTopicSessions()
    {
        return $this->hasMany(TherapyTopicSession::class, 'session_id');
    }

    // SCRUM-212: uses an already-eager-loaded `therapyTopicSessions` relation when present (the
    // counsellor calendar aggregate renders many sessions in one response and eager-loads this to
    // avoid two queries per session) -- falls back to the original live query otherwise, so every
    // existing single-session call site is unaffected.
    public function getCurrentTopicAttribute()
    {
        if ($this->relationLoaded('therapyTopicSessions')) {
            return $this->therapyTopicSessions->firstWhere('current', true)?->therapyTopic;
        }

        return $this->therapyTopicSessions()->whereCurrent()->first()?->therapyTopic;
    }

    public function messages()
    {
        return $this->morphMany(Message::class, 'for');
    }

    // TT-3.1a/SCRUM-274: every video "epoch" this Session has ever had -- ended and current.
    // Callers looking for the currently-open one filter ->whereNull('ended_at') themselves
    // (see JoinVideoSessionAction/LeaveVideoSessionAction) rather than this relation assuming
    // there's always exactly one to find.
    public function videoSessions()
    {
        return $this->hasMany(VideoSession::class);
    }

    // TT-3.1e-a/SCRUM-280: PER_SESSION-scoped video consent grants for this specific session --
    // a PER_THERAPY grant lives on the parent Therapy's own morphMany instead (see Therapy model).
    public function videoConsents()
    {
        return $this->morphMany(VideoConsent::class, 'consentable');
    }

    // TT-3.1e-e/SCRUM-284: exactly-once guardian video-consent reminder tracking for this
    // session -- see VideoConsentReminder's own docblock. SCRUM-313: one per ward.
    public function videoConsentReminders()
    {
        return $this->hasMany(VideoConsentReminder::class);
    }

    // SCRUM-445: who came to an in-person session (one row per client or member).
    public function attendances()
    {
        return $this->hasMany(SessionAttendance::class);
    }

    public function transactions()
    {
        return $this->morphMany(Transaction::class, 'for');
    }

    // See TherapyTrait::latestTransaction()'s comment: explicit 'created_at' column (not the
    // id-based default), and "latest" is across all eligible payers, not the current viewer.
    public function latestTransaction()
    {
        return $this->morphOne(Transaction::class, 'for')->latestOfMany('created_at');
    }

    // TT-7.4d-a/SCRUM-258: mirrors TherapyTrait::latestTransactionFor()'s identical counterpart --
    // Session doesn't use TherapyTrait (it duplicates transactions()/latestTransaction()
    // independently above), so this is added here too rather than left missing for the one model
    // SessionResource's own viewer-scoped field actually needs it on.
    public function latestTransactionFor(User $user)
    {
        // SCRUM-595: never a duplicate refused as ALREADY_PAID -- the place stays paid by the payment before it.
        return $this->transactions()->where('user_id', $user->id)
            ->where('status', '!=', TransactionStatusEnum::alreadyPaid->value)
            ->latest('created_at')->first();
    }

    // SCRUM-442: see Therapy:: and GroupTherapy::showsSessionLocationTo(). Only asked when there is a place to
    // show, so an online session never loads its therapy for this.
    public function showsLocationTo(?User $user): bool
    {
        return $user !== null && (bool) $this->for?->showsSessionLocationTo($user);
    }

    public function hasLocation(): bool
    {
        return ! is_null($this->latitude) || ! is_null($this->longitude) || filled($this->landmark);
    }

    // SCRUM-263/368: see Therapy:: and GroupTherapy::showsPaymentStatusTo(). For a group, the cheap
    // checks come first, so a plain member's session list never loads the group.
    public function showsPaymentStatusTo(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($this->for_type === GroupTherapy::class && ! $user->counsellor && ! $user->isAdmin()) {
            return false;
        }

        return (bool) $this->for?->showsPaymentStatusTo($user);
    }

    public function addedby()
    {
        return $this->morphTo('addedby');
    }

    public function updatedby()
    {
        return $this->morphTo('updatedby');
    }

    public function cases(): MorphToMany
    {
        return $this
            ->morphToMany(TherapyCase::class, 'caseable', 'caseables', relatedPivotKey: 'case_id')
            ->withTimestamps();
    }

    public function getUsersAttribute()
    {
        $users = [];

        if ($this->for_type == Therapy::class) {
            $users[] = $this->for->addedby;
            $users[] = $this->for->counsellor->user;
        } elseif ($this->for_type == GroupTherapy::class && $this->for) {
            $users = $this->for->sessionParticipants()->all();
        }

        return $users;
    }

    // SCRUM-457: who hears about a change to this session (created, updated, started, ended, failed, abandoned,
    // deleted), other than $actor. A group's session goes to the people the scheduler's own notices reach
    // (GroupTherapy::sessionParticipants() -- no inactive counsellor, former member, closed account or paused minor),
    // plus a minor creator's guardians, as a one-to-one therapy's getOtherUsers() adds a minor client's. A one-to-one
    // therapy's recipients are unchanged.
    public function otherParticipants(User $actor): Collection
    {
        $for = $this->for;

        if (! $for instanceof GroupTherapy) {
            return collect($for?->getOtherUsers($actor) ?? []);
        }

        // SCRUM-609: only the creator's guardians that count, and only while the creator is a minor.
        return $for->sessionParticipants()
            ->merge($for->minorClientGuardians())
            ->reject(fn (User $user) => $user->is($actor))
            ->unique('id')
            ->values();
    }

    public function scopeWhereInSession($query)
    {
        return $query
            ->whereStatusIn([
                SessionStatusEnum::in_session->value,
                SessionStatusEnum::in_session_confirmation->value,
            ]);
    }

    // SCRUM-369: the one definition of "active" -- in session, or not finished and either starting
    // within five minutes or inside its time window. Used both by the page (getActiveSession) and by
    // the scheduler's session.started announcement (TherapyTrait::activeSession), so a page loaded
    // after the one announcement already shows what was announced.
    public function scopeWhereActive($query)
    {
        return $query->where(fn ($query) => $query
            ->whereInSession()
            ->orWhere(fn ($query) => $query
                ->whereStatusNotIn(SessionStatusEnum::finished())
                ->where(fn ($query) => $query
                    ->whereFiveOrLessMinutesToStart()
                    ->orWhere(fn ($query) => $query->whereHasStartedAndNotEnded()))));
    }

    public function scopeWhereIsNotUserWhoConfirmedHeld($query, User|Counsellor $model)
    {
        // Excludes a session only when it's HELD_CONFIRMATION *and* the given model is the one
        // who set it there (waiting on the other party). The previous version's `Status` column
        // (wrong case) combined with independent `whereNot`/`orWhereNot` clauses meant this
        // excluded nearly every row: `updatedby_type`/`updatedby_id` are null until a session has
        // gone through at least one status change, so `updatedby_type != $model::class` evaluated
        // to SQL NULL (falsy) for any freshly "IN_SESSION" session, hiding it from
        // Therapy/GroupTherapy::getActiveSession() entirely.
        return $query
            ->whereNot(function ($query) use ($model) {
                $query
                    ->where('status', SessionStatusEnum::held_confirmation->value)
                    ->where('updatedby_id', $model->id)
                    ->where('updatedby_type', $model::class);
            });
    }

    public function isParticipant(User $user): bool
    {
        return (bool) $this->for?->isParticipant($user);
    }

    // TT-3.1b/SCRUM-275 security-review finding: was `$this->for?->isNotParticipant($user)`,
    // which returned null (falsy) rather than true when `for` doesn't resolve (an orphaned/
    // soft-deleted parent, a for_type/for_id mismatch, SessionFactory's own default `for_id => 1`
    // with no matching row) -- fail-OPEN for any authorization check that does
    // `if ($session->isNotParticipant($user)) { deny }`, since a missing `for` would silently
    // authorize everyone instead of no one. Mirrors Therapy::isNotParticipant()/
    // GroupTherapy::isNotParticipant()'s own established convention (negate isParticipant(),
    // which already fails closed via the same `?->` chain: `!null === true`).
    public function isNotParticipant(User $user): bool
    {
        return ! $this->isParticipant($user);
    }

    // SCRUM-380: TherapyTrait::hidesIdentityOf() of this session's therapy. Fails closed: a session
    // whose therapy can't be resolved hides everyone (the old isAnonymousFor() showed everyone).
    public function hidesIdentityOf(User $subject): bool
    {
        return ! $this->for || $this->for->hidesIdentityOf($subject);
    }

    // SCRUM-602: TherapyTrait::showsPeopleAsMembersTo() of its therapy or group (masked when that can't be found).
    public function showsPeopleAsMembersTo(?User $viewer): bool
    {
        return ! $this->for || $this->for->showsPeopleAsMembersTo($viewer);
    }

    public function scopeWhereIsParticipant($query, User $user)
    {
        return $query
            ->where(function ($query) use ($user) {
                $query->whereHasMorph('for', '*', function ($query) use ($user) {
                    $query->whereIsParticipant($user);
                });
            });
    }

    public function scopeWhereName($query, $name)
    {
        return $query->where('name', $name);
    }

    public function scopeWhereHeld($query)
    {
        return $query->where('status', SessionStatusEnum::held->value);
    }

    public function scopeWherePending($query)
    {
        return $query->where('status', SessionStatusEnum::pending->value);
    }

    public function doesNotAcceptMessage()
    {
        return ! $this->acceptsMessage();
    }

    public function acceptsMessage()
    {
        return $this->type == SessionTypeEnum::online->value &&
            in_array($this->status, [
                SessionStatusEnum::pending->value, // TODO remove it if it does not make sense
                SessionStatusEnum::in_session->value,
                SessionStatusEnum::in_session_confirmation->value,
            ]);
    }

    public function scopeWhereStatusIn($query, $statuses)
    {
        return $query->whereIn('status', $statuses);
    }

    public function scopeWhereStatusNotIn($query, $statuses)
    {
        return $query->whereNotIn('status', $statuses);
    }

    public function scopeWherePaid($query)
    {
        return $query->where('payment_type', TherapyPaymentTypeEnum::paid->value);
    }

    public function scopeWhereFree($query)
    {
        return $query->where('payment_type', TherapyPaymentTypeEnum::free->value);
    }

    public function scopeWhereTherapyId($query, $therapyId)
    {
        return $query
            ->whereTherapy()
            ->where('for_id', $therapyId);
    }

    public function scopeWhereTherapy($query)
    {
        return $query
            ->where('for_type', Therapy::class);
    }

    public function scopeWhereGroupTherapyId($query, $groupTherapyId)
    {
        return $query
            ->whereGroupTherapy()
            ->where('for_id', $groupTherapyId);
    }

    public function scopeWhereGroupTherapy($query)
    {
        return $query->where(function ($query) {
            $query->where('for_type', GroupTherapy::class);
        });
    }

    public function scopeWhereNameLike($query, $name)
    {
        return $query->whereContains('name', (string) $name);
    }

    public function scopeWhereOnline($query)
    {
        return $query->where('type', SessionTypeEnum::online->value);
    }

    public function scopeWhereNotPending($query)
    {
        return $query->whereNot('status', SessionStatusEnum::pending->value);
    }

    public function scopeWhereInPerson($query)
    {
        return $query->where('type', SessionTypeEnum::in_person->value);
    }

    // [the therapy's kind, the page a notice links to]. Session-join fixes: $join -- a notice about getting into the
    // session (it is about to start, has started, or waits for its start or end to be confirmed) -- links an online
    // session to the therapy's chat page, where the call and the session bar are. Anything else, and an in-person session
    // (its attendance is on the therapy page), links the therapy page.
    public function getNotificationActionData(bool $join = false)
    {
        $individual = $this->for_type == Therapy::class;
        $type = $individual ? 'Therapy' : 'Group Therapy';

        if ($join && $this->type == SessionTypeEnum::online->value) {
            return [$type, $individual
                ? route('therapies.chat', ['therapyId' => $this->for_id])
                : route('group.therapies.chat', ['groupTherapyId' => $this->for_id])];
        }

        return [$type, url($individual ? "therapies/{$this->for_id}" : "group-therapies/{$this->for_id}")];
    }

    // Session-join fixes: a notice's button -- [label, url] -- for getNotificationActionData($join): "Open the session"
    // into an online session's chat page, else "Open the therapy" / "Open the group therapy".
    public function notificationAction(bool $join): array
    {
        [$type, $url] = $this->getNotificationActionData($join);

        $label = match (true) {
            $join && $this->type == SessionTypeEnum::online->value => __('sessions.notice.open_session'),
            $type === 'Therapy' => __('sessions.notice.open_therapy'),
            default => __('sessions.notice.open_group_therapy'),
        };

        return [$label, $url];
    }

    public function getForChannelName()
    {
        if ($this->for_type == Therapy::class) {
            return "therapies.{$this->for_id}";
        }

        // groupTherapies (camelCase): must match the presence channel registered in
        // routes/channels.php and joined by useTherapyState.js -- channel names are
        // case-sensitive on the wire, so a casing mismatch here means broadcasts silently
        // never reach the channel the frontend actually joined.
        return "groupTherapies.{$this->for_id}";
    }
}

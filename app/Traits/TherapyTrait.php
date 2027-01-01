<?php

namespace App\Traits;

use App\Actions\Recording\EndSessionRecordingsAction;
use App\Actions\Session\EnsureConfirmedByAnotherPersonAction;
use App\Enums\ConstantsEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\Discussion;
use App\Models\GroupTherapy;
use App\Models\Language;
use App\Models\Message;
use App\Models\Religion;
use App\Models\Request;
use App\Models\Session;
use App\Models\TherapyCase;
use App\Models\TherapyTopic;
use App\Models\Transaction;
use App\Models\User;
use App\Support\AdminAuthority;
use App\Support\AdminInvolvement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

trait TherapyTrait
{
    // SCRUM-369: the session that is on now (or starts within five minutes) -- Session::whereActive,
    // the same rule getActiveSession() uses for the page. Through the sessions() relation, so a group
    // gets its own sessions: this used to filter on for_type = Therapy, so a group looked up
    // whichever individual therapy shared its id.
    public function getActiveSessionAttribute()
    {
        return $this->sessions()->whereActive()->first();
    }

    // SCRUM-369: the same for case discussions -- read by the scheduler's discussion.started
    // broadcast, which used to ask for this attribute when it didn't exist (always null).
    public function getActiveDiscussionAttribute()
    {
        return $this->discussions()->whereActive()->first();
    }

    // Memoized (SCRUM-212): Eloquent's morphTo eager loading shares one model instance across
    // every sibling that references the same parent row (confirmed: $session1->for === $session2->for
    // for two sessions on the same Therapy), but this accessor itself isn't cached by Eloquent --
    // rendering N sessions for the same therapy via TherapyMiniResource re-ran this COUNT query N
    // times against the identical, already-known-same object. The counsellor calendar aggregate is
    // the first caller to render many sessions (and therefore many `for` accesses) in one response.
    protected ?int $sessionsHeldCache = null;

    public function getSessionsHeldAttribute()
    {
        // SCRUM-386: a list loads this as a count (PreloadGroupTherapyListAction).
        if (isset($this->attributes['sessions_held_count'])) {
            return (int) $this->attributes['sessions_held_count'];
        }

        return $this->sessionsHeldCache ??= $this->sessions()->whereHeld()->count();
    }

    public function getSessionsCreatedAttribute()
    {
        return $this->sessions()->count();
    }

    public function getPaidSessionsAttribute()
    {
        return $this->sessions()->wherePaid()->count();
    }

    public function getFreeSessionsAttribute()
    {
        return $this->sessions()->whereFree()->count();
    }

    // SCRUM-392: resources send the raw status (e.g. IN_SESSION) for logic, and this for display.
    public function getStatusLabel(): string
    {
        return strtolower(str_replace('_', ' ', (string) $this->status));
    }

    public function getActiveDiscussion(Counsellor $counsellor)
    {
        return $this->discussions()
            ->where(function ($query) use ($counsellor) {
                $query
                    ->whereIsParticipant($counsellor)
                    ->whereActive();
            })
            ->first();
    }

    public function getActiveSession(User $user)
    {
        $active = $this->sessions()
            ->where(function ($query) use ($user) {
                $query
                    ->whereIsParticipant($user)
                    ->whereIsNotUserWhoConfirmedHeld($user)
                    ->whereActive();
            })
            ->first();

        return $active ?? $this->endWaitingOn($user);
    }

    // SCRUM-539 (browser QA): a session the other side has ended waits (HELD_CONFIRMATION) for this viewer to confirm --
    // but only an administrator ends one before its end time (EnsureSessionIsPastItsEndAction), so it is past its window
    // and whereActive() never finds it: nobody was ever offered "End session for you". So the page's lookup -- and only
    // it: the activeSession attribute and whereActive() gate creating sessions, proposals, the scheduler's broadcast and
    // video consent, and nothing closes a HELD_CONFIRMATION (FailUnheldSessionsAction leaves it), so one lingering there
    // must never block a new session -- falls back to the latest such session THIS viewer may confirm
    // (EnsureConfirmedByAnotherPersonAction::mayConfirm: the other side, taking part). Never to the asker or someone on
    // their side: as the page's active session it counts as "in session" there and would hide their actions (proposing a
    // time, editing or ending the therapy) for good, since nothing ever closes it. Only one that ended within
    // CONFIRM_END_WITHIN_DAYS (code review): an old unconfirmed one isn't put in front of anyone to confirm -- and bill --
    // long after the fact. A session live now always wins (the query above). The caller has checked participation.
    public const CONFIRM_END_WITHIN_DAYS = 7;

    private function endWaitingOn(User $user)
    {
        return $this->sessions()
            ->where('status', SessionStatusEnum::held_confirmation->value)
            ->where('end_time', '>=', now()->subDays(self::CONFIRM_END_WITHIN_DAYS))
            ->whereIsNotUserWhoConfirmedHeld($user)
            ->when($user->counsellor, fn ($query) => $query->whereIsNotUserWhoConfirmedHeld($user->counsellor))
            ->latest('end_time')
            ->latest('id')
            ->limit(5)
            ->get()
            ->each->setRelation('for', $this)
            ->first(fn (Session $session) => EnsureConfirmedByAnotherPersonAction::mayConfirm($session, $user));
    }

    public function addedby()
    {
        // withTrashed: see Therapy::counsellor() -- addedby (User or Counsellor) may have
        // since deleted their account.
        return $this->morphTo('addedby')->withTrashed();
    }

    public function topics()
    {
        return $this->morphMany(TherapyTopic::class, 'topicable');
    }

    public function messages()
    {
        return $this->morphMany(Message::class, 'for');
    }

    public function sessions()
    {
        return $this->morphMany(Session::class, 'for');
    }

    public function transactions()
    {
        return $this->morphMany(Transaction::class, 'for');
    }

    // Latest across ALL eligible payers for this model, not scoped to the current viewer -- a
    // GroupTherapy with multiple members each attempting to pay can surface one member's
    // pending/failed attempt to a different member. Explicit 'created_at' column: latestOfMany()
    // defaults to ordering by 'id', which coincides with insertion order today (every Transaction
    // row is created once via InitiatePaystackChargeAction and only ever updated afterwards) but
    // is not the same guarantee as this codebase's usual `->latest()` (created_at-based)
    // convention -- keep it explicit so a future insert path can't silently break "latest".
    public function latestTransaction()
    {
        return $this->morphOne(Transaction::class, 'for')->latestOfMany('created_at');
    }

    // TT-7.4d-a/SCRUM-258: the viewer-scoped counterpart to latestTransaction() above -- promoted
    // from SessionResource's own identical inline `viewerTransaction` closure (TT-7.7b/SCRUM-250,
    // TT-7.7e/SCRUM-253) so GroupTherapyResource/SessionResource/TT-7.4d-d's roster all share one
    // implementation instead of three near-identical copies. For an individual Therapy/Session
    // this degenerates to the same row latestTransaction() already returns (exactly one payer);
    // for a GroupTherapy it's the difference between "the group's own latest attempt by ANYONE"
    // and "MY OWN latest attempt" -- the two must never be conflated on a multi-payer model.
    public function latestTransactionFor(User $user)
    {
        // SCRUM-595: never a duplicate refused as ALREADY_PAID -- the place stays paid by the payment before it.
        return $this->transactions()->where('user_id', $user->id)
            ->where('status', '!=', TransactionStatusEnum::alreadyPaid->value)
            ->latest('created_at')->first();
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

    // SCRUM-114: the viewer's card state on a list (ResolveTherapyCardStateAction) -- never saved.
    public ?array $viewerCard = null;

    // SCRUM-180: who pays for it, for its client only (ResolveTherapySponsorAction).
    public ?array $viewerSponsor = null;

    public function pendingRequestFor(?Counsellor $counsellor)
    {
        if (is_null($counsellor)) {
            return null;
        }

        // SCRUM-389: or their own offer to help (an assistance request FROM them), so the page can
        // say "offer sent" -- the OR grouped, so it can't escape the pending/for filters.
        return Request::query()
            ->wherePending()
            ->whereFor($this)
            ->where(fn ($query) => $query
                ->whereTo($counsellor)
                ->orWhere(fn ($query) => $query
                    ->whereFrom($counsellor)
                    ->whereIn('type', Request::ASSISTANCE_TYPES)))
            ->latest()
            ->first();
    }

    // Unlike pendingRequestFor() above (assistance requests to or from the Counsellor), a session
    // schedule proposal's `to` alternates between the client User and the Counsellor across
    // counter-offer rounds (SCRUM-207/TT-2.5b) -- so this is scoped by `for`/`type` only, not `to`.
    public function pendingSessionScheduleProposal()
    {
        return $this->requests()
            ->wherePending()
            ->whereType(RequestTypeEnum::sessionScheduleProposal->value)
            ->latest()
            ->first();
    }

    // SCRUM-351/354: only public therapies and groups can be liked or commented on -- and their
    // comments read. A private therapy's likes and comments don't exist as far as anyone can tell.
    public function acceptsPublicEngagement(): bool
    {
        return (bool) $this->public;
    }

    // SCRUM-354: whether $user is one of this therapy's own anonymous people (its anonymous client,
    // or an anonymous group member/creator) -- their comments show the anonymous label. Anyone else
    // commenting on a public therapy is never masked, even when the therapy itself is anonymous:
    // that includes someone who has left the group (hidesIdentityOf() alone would mask them, as a
    // former member, so the "one of its own people" check stays explicit). A comment written while
    // they were a member keeps its recorded `anonymous` snapshot (CreateCommentAction).
    // SCRUM-380: the masking half is hidesIdentityOf(), which agrees with the old rule for every
    // client, creator and member.
    public function isAnonymousParticipant(User $user): bool
    {
        $isClientOrMember = $this instanceof GroupTherapy
            ? $this->isUser($user) || $this->users->contains('id', $user->id)
            : (bool) $this->addedby?->is($user);

        return $isClientOrMember && $this->hidesIdentityOf($user);
    }

    // SCRUM-380: whether $subject's identity (their real user id in chat and on sessions, their name
    // in the assistance-accepted notification) is withheld from everyone else. isMaskedToOthers()
    // is the rule, and on top of it -- so that nothing the old isAnonymousFor() masked is shown now
    // -- everyone in a therapy whose own flag is anonymous, and anyone whose own membership row is
    // anonymous. Together that's exactly the old rule plus isMaskedToOthers()'s extra masking:
    // - a person who left a group, or anyone else with no row (an administrator), in a
    //   non-anonymous group is now masked (the old rule showed them);
    // - a counsellor acting through their own User account stays masked where they were (an
    //   anonymous therapy), though isMaskedToOthers() alone would show them.
    // Viewer-relative exemptions (the subject seeing themselves) are the caller's.
    public function hidesIdentityOf(User $subject): bool
    {
        if ($this->anonymous) {
            return true;
        }

        if (! $this instanceof GroupTherapy) {
            return $this->isMaskedToOthers($subject);
        }

        // A page of messages, sessions or comments shares one group instance: its members are
        // loaded once (as the old rule did), not one membership query per row.
        $this->loadMissing('users');

        return $this->isMaskedToOthers($subject) || (bool) $this->membershipOf($subject)?->anonymous;
    }

    // SCRUM-382: the one rule for whether this therapy is paused for a missing guardian as $viewer
    // sees it -- used by the write gate (EnsureMinorHasActiveGuardianAction) and by the page state
    // (the resources' viewerAccessPaused / clientAccessPaused), so the two can't disagree.
    //  - viewer: $viewer is a minor with no active guardian taking part as a client or member.
    //    Someone acting as this therapy's own counsellor is never the minor it is paused for, so
    //    their own age isn't asked.
    //  - client: only for someone acting as an individual therapy's counsellor (null for everyone
    //    else, and when $counterparty is false): whether its client is paused, which makes that
    //    counsellor read-only too (SCRUM-288 Q5).
    // $actsAsCounsellor: when the caller already knows (otherwise worked out here, and only when it
    // matters -- an adult who isn't paused costs no query). $fresh re-reads (inside a lock). No
    // viewer (a guest) is never paused.
    /** @return array{viewer: bool, client: ?bool} */
    public function pauseStateFor(?User $viewer, bool $fresh = false, ?bool $actsAsCounsellor = null, bool $counterparty = true): array
    {
        if (! $viewer) {
            return ['viewer' => false, 'client' => null];
        }

        $actsAs = function () use ($viewer, &$actsAsCounsellor): bool {
            return $actsAsCounsellor ??= (bool) ($viewer->counsellor && $this->isCounsellor($viewer->counsellor));
        };

        $client = null;
        if ($counterparty && ! $this instanceof GroupTherapy && $actsAs()) {
            $client = $this->addedby_type === User::class && $this->addedby && $this->addedby->isPausedForMissingGuardian($fresh);
        }

        // SCRUM-589: an administrator has no exemption as a client or member, but one overseeing a therapy they take no
        // part in isn't acting as a client: never paused there (asked only of a paused minor, so no extra query else).
        return [
            'viewer' => $viewer->isPausedForMissingGuardian($fresh) && ! $actsAs() && (! $viewer->isAdmin() || $this->isParticipant($viewer)),
            'client' => $client,
        ];
    }

    // SCRUM-379: how $subject is labelled to everyone ELSE -- the presence channels
    // (routes/channels.php), the name minted into a video token (JoinVideoSessionAction) and the
    // name the call UI shows (GetVideoParticipantDisplayNameAction). The rule itself is
    // isMaskedToOthers(), defined on each model: it used to be copied in all three places.
    // SCRUM-379 (architect review): each model defines these; declared here so the polymorphic calls
    // (JoinVideoSessionAction, routes/channels.php, the lookup action) rely on a contract, not luck.
    abstract public function isMaskedToOthers(User $subject): bool;

    abstract public function allowsCameraFor(User $user): bool;

    // SCRUM-340/362/363/73, shared with SCRUM-32: someone too close to this therapy or group to oversee
    // anything about it -- a participant; for a group also a former member (allMemberships()) or one of
    // its counsellors; or a guardian of its client or of any member, former ones too (the cautious
    // choice: it only ever keeps more administrators away, never fewer). $wardIds: theirs, when the
    // caller has them already.
    // SCRUM-587: AdminAuthority::over() answers "not involved" straight away for a therapy or group outside
    // AdminInvolvement::careSubjectIds() (therapyIds()/groupIds(), in SQL) -- those must stay a SUPERSET of this rule. A
    // new way to be involved here needs adding there too (AdminAuthorityTest runs the involvement cases through both).
    public function involvesInOversight(User $user, ?Collection $wardIds = null): bool
    {
        if ($this->isParticipant($user)) {
            return true;
        }

        $isGroup = $this instanceof GroupTherapy;
        if ($isGroup && ($this->allMemberships()->whereKey($user->id)->exists()
            || ($user->counsellor && $this->counsellors()->whereKey($user->counsellor->id)->exists()))) {
            return true;
        }

        $wardIds ??= $user->wardIds();
        if ($wardIds->isEmpty()) {
            return false;
        }

        $client = $this->addedby;
        if ($client instanceof User && $wardIds->contains($client->id)) {
            return true;
        }

        return $isGroup && $this->allMemberships()->whereIn('users.id', $wardIds)->exists();
    }

    // SCRUM-602 (the user's decisions): whether $viewer sees this PUBLIC therapy's or group's people -- its client, its
    // creator when that is a client, and its members; never its counsellors, who are named -- as "Member"
    // (memberView()): no name, username or id. That is everyone reading a public one who isn't one of them: a signed-in
    // outsider, or a guest (always). Its client, creator, members and counsellors (isParticipant) and an administrator
    // overseeing it (AdminAuthority::over) see names; so does an ACTIVE guardian of a 1:1 therapy's client -- their
    // ward's own therapy -- and no other guardian: in a group a guardian is an outsider like anyone else (review: a
    // member's parent must not learn who the other members are). A private one is read only by its people, an overseeing
    // administrator, a guardian and a counsellor it invited or is discussing it with -- all keep names, as their
    // Requests lists show them. Anonymity is applied first and is unchanged. Remembered for the request, so a page of
    // messages or sessions asks once.
    public function showsPeopleAsMembersTo(?User $viewer): bool
    {
        if (! $viewer) {
            return true;
        }

        if (! $this->public) {
            return false;
        }

        $key = 'people_as_members:'.static::class.":{$this->getKey()}:{$viewer->id}";

        // Its own people first (no guardianship query for them).
        return AdminInvolvement::remember($key, fn () => ! $this->isParticipant($viewer)
            && ! AdminAuthority::over($viewer, $this)
            && ! $this->isGuardianOfItsMinorClient($viewer));
    }

    // SCRUM-602: $viewer is an active guardian (Guardianship::active: an adult, unsuspended guardian) of this 1:1
    // therapy's client, and that client is still a minor (re-check: a guardianship row stays after the ward turns 18 --
    // an adult is nobody's ward, as PaymentHistoryController::ward treats them). The (cached) ward ids only rule everyone
    // else out without a query.
    public function isGuardianOfItsMinorClient(User $viewer): bool
    {
        if ($this instanceof GroupTherapy || $this->addedby_type !== User::class || ! $this->addedby) {
            return false;
        }

        return $viewer->wardIds()->contains($this->addedby_id)
            && $viewer->isActiveGuardianOfMinor($this->addedby);
    }

    // SCRUM-609: the guardians told about this therapy or group as its client's (or creator's) -- a client who was a
    // minor when it began (clientIsMinor(), the stable snapshot) and is one still, and only their guardians that count
    // (User::guardiansWhileMinor()). Was every guardianship row, which stays after the ward turns 18.
    public function minorClientGuardians(): Collection
    {
        if (! $this->clientIsMinor() || ! $this->addedby instanceof User) {
            return collect();
        }

        return $this->addedby->guardiansWhileMinor();
    }

    // SCRUM-602: how one of its people is shown to a viewer showsPeopleAsMembersTo() is true for -- the shape of the
    // anonymous one, the label "Member" instead.
    public static function memberView(): array
    {
        return ['id' => null, 'fullName' => __('therapy.member_label'), 'isUser' => true];
    }

    // The subject's name as everyone ELSE sees it (not viewer-relative, hence "Of").
    public function displayNameOf(User $subject): string
    {
        return $this->isMaskedToOthers($subject) ? ConstantsEnum::anonymousUserLabel->value : $subject->name;
    }

    // Extracted from four independent copies of this same ternary (TherapyResource,
    // GroupTherapyResource, TherapyMiniResource, GroupTherapyMiniResource) -- SCRUM-212: the
    // counsellor calendar aggregate is the first place needing this outside those four resources,
    // and a fifth inline copy wasn't warranted. Anonymity only ever applies to a User (client)
    // addedby, never a Counsellor one, and never masks the addedby's own view of their own record.
    // SCRUM-379: the creator's side of isMaskedToOthers(), the same rule every other label uses.
    public function addedByUserIsMaskedFor(?User $viewer): bool
    {
        if ($this->addedby_type !== User::class || ! $this->addedby) {
            return false;
        }

        return ! $this->addedby->is($viewer) && $this->isMaskedToOthers($this->addedby);
    }

    public function scopeWhereAddedby($query, Model $model)
    {
        return $query->where(function ($query) use ($model) {
            $query
                ->where('addedby_type', $model::class)
                ->where('addedby_id', $model->id);
        });
    }

    public function scopeWherePublic($query)
    {
        return $query->where('public', true);
    }

    public function requests()
    {
        return $this->morphMany(Request::class, 'for');
    }

    public function discussions()
    {
        return $this->morphMany(Discussion::class, 'for');
    }

    // SCRUM-448: when the therapy ends or is deleted, each session still open is closed -- with ended_at, as the
    // lifecycle does -- and sessions already finished keep their status (a failed or abandoned one never becomes held).
    //  - never started (PENDING, or a start not yet confirmed) => FAILED;
    //  - started but not ended by both sides (IN_SESSION, HELD_CONFIRMATION) => ABANDONED.
    // Never HELD, so never billed (security review): nobody acts here, so a one-sided "it was held" can't be confirmed --
    // ending the therapy mustn't finish it as held and bill an organisation for it.
    // Each one under its own row lock and re-read, so a confirmation landing at the same moment isn't overwritten.
    public function endSessions()
    {
        $this->sessions()
            ->whereStatusNotIn(SessionStatusEnum::finished())
            ->pluck('id')
            ->each(fn (int $id) => DB::transaction(function () use ($id) {
                $session = Session::query()->whereKey($id)->lockForUpdate()->first();

                if (! $session || in_array($session->status, SessionStatusEnum::finished(), true)) {
                    return;
                }

                $session->update([
                    'status' => in_array($session->status, [
                        SessionStatusEnum::pending->value,
                        SessionStatusEnum::in_session_confirmation->value,
                    ], true) ? SessionStatusEnum::failed->value : SessionStatusEnum::abandoned->value,
                    'ended_at' => $session->ended_at ?? now(),
                ]);

                // SCRUM-491 (review H1/M1): its recording stops with it (queued, after commit).
                EndSessionRecordingsAction::queue($session->id);
            }));
    }

    public function getTopicsCountAttribute()
    {
        return $this->topics()->count();
    }

    // SCRUM-217/TT-7.5a: defaults to false (trust-based) for any therapy predating this feature,
    // or whose payment_data is currently null (e.g. a FREE therapy).
    //
    // TT-7.5b-b2/SCRUM-266 (architect finding, mandatory): moved here from Therapy itself so
    // GroupTherapy (which also uses this trait) picks it up too -- reading
    // `$therapy->strictPaymentGate` off a GroupTherapy previously silently resolved to `null` via
    // Eloquent's "no such attribute/accessor" fallback, and `! null` is `true`, so
    // EnsureStrictPaymentGateSatisfiedAction's own guard (`! $therapy->strictPaymentGate`) would
    // have short-circuited to "gate satisfied, let them in" for EVERY GroupTherapy regardless of
    // its actual setting -- a silent bypass, not a crash, and the reason this had to move before
    // that action's own type-hint could be widened.
    public function getStrictPaymentGateAttribute()
    {
        return (bool) data_get($this->payment_data, 'strictPaymentGate', false);
    }

    // TT-4.10b/SCRUM-291: prefers the stable client_was_minor_at_creation snapshot (TT-4.10a) --
    // captured once, at creation, from the client's live isAdult() at that exact moment -- over
    // a live isAdult() re-check, which is exactly what SCRUM-287 found could be bypassed by a
    // later self-service dob edit. Falls back to a live check only for a row with no snapshot at
    // all (this column predates every existing row) or a genuinely not-applicable one (a
    // Counsellor-created GroupTherapy has no single "client" this applies to -- addedby isn't
    // even a User to check isAdult() on).
    // SCRUM-558: whether its sessions can go on at all -- EnsureTherapyCanProceedAction's rules asked of nobody in
    // particular (the platform deciding a session's end), as a yes/no: an individual therapy's counsellor isn't suspended
    // and its client isn't a minor paused for a missing guardian; a group has an active counsellor who isn't suspended
    // and neither its user creator nor any current member is a paused minor. The pause is read from the database in one
    // query (User::wherePausedForMissingGuardian), never from a guardian relation an earlier read may have loaded.
    public function canProceed(): bool
    {
        $counsellorsOk = $this instanceof GroupTherapy
            ? $this->activeCounsellors()->contains(fn (Counsellor $counsellor) => ! $counsellor->isSuspended())
            : $this->counsellor !== null && ! $this->counsellor->isSuspended();

        if (! $counsellorsOk) {
            return false;
        }

        $clientIds = collect([$this->addedby instanceof User ? $this->addedby->id : null])
            ->merge($this instanceof GroupTherapy ? $this->users()->pluck('users.id') : [])
            ->filter()->unique()->values()->all();

        return $clientIds === [] || ! User::query()
            ->whereKey($clientIds)
            ->wherePausedForMissingGuardian()
            ->get(['id', 'dob'])
            ->contains(fn (User $user) => ! $user->isAdult());
    }

    public function clientIsMinor(): bool
    {
        if (! is_null($this->client_was_minor_at_creation)) {
            return $this->client_was_minor_at_creation;
        }

        return $this->addedby_type === User::class && $this->addedby && ! $this->addedby->isAdult();
    }
}

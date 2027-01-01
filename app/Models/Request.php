<?php

namespace App\Models;

use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Enums\FileTagEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Support\AdminInvolvement;
use App\Support\AdminRequestQueue;
use App\Traits\HasTaggedFiles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

class Request extends Model
{
    use HasFactory, HasTaggedFiles;

    protected $fillable = ['data', 'type', 'status', 'expires_at', 'round', 'reminder_sent_at'];

    protected $casts = [
        'data' => 'array',
        'expires_at' => 'datetime',
        'reminder_sent_at' => 'datetime',
        'responded_at' => 'datetime',
    ];

    // SCRUM-387: who is answering which request right now (answeredBy()), for the saving hook.
    private static ?array $answering = null;

    // SCRUM-362: stamp the moment a request first leaves PENDING (accepted, rejected, superseded or
    // made moot) -- once, so a later change to the row never moves it. Query-builder updates skip
    // this hook, so those few call sites set responded_at themselves.
    // SCRUM-387: when that change is someone answering it (answeredBy()), who answered, in the same
    // write -- so only the save that actually decides it is stamped, never a no-op re-answer.
    protected static function booted(): void
    {
        static::saving(function (Request $request) {
            // A new row without a status is PENDING (the column's default).
            if ($request->status && $request->status !== RequestStatusEnum::pending->value && is_null($request->responded_at)) {
                $request->responded_at = now();

                if (self::$answering && (int) $request->getKey() === self::$answering['request'] && is_null($request->responded_by_id)) {
                    $request->responded_by_id = self::$answering['user'];
                }
            }
        });

        // SCRUM-387: the admin area's cached to-do counts include every admin queue request, so a
        // new one or a change of status starts them again -- after commit, so a read in between
        // can't cache the old figures under the new generation, and best effort, so a cache
        // failure never undoes the change. Query-builder updates skip this, as above.
        static::saved(function (Request $request) {
            if (! AdminRequestQueue::includes($request->type) || ! ($request->wasRecentlyCreated || $request->wasChanged('status'))) {
                return;
            }

            self::adminQueueChanged(['request' => $request->id]);
        });
    }

    // SCRUM-387/388: the admin area's cached to-do counts start again once the current transaction
    // commits -- best effort, so a cache failure never undoes the change. The `saved` hook above
    // calls it; so must any write to admin queue requests that skips that hook (a query-builder
    // update, saveQuietly()): DeleteCounsellorAction, AnonymiseClosedAccountAction. The other bulk
    // "made moot" updates only ever touch therapy, group and membership requests, never queue types.
    public static function adminQueueChanged(array $context = []): void
    {
        GetAdminToDoCountsAction::forgetAfterCommit($context);
    }

    // SCRUM-387: runs $answer with $user recorded as the one answering $request (booted()).
    public static function answeredBy(User $user, self $request, callable $answer): mixed
    {
        $previous = self::$answering;
        self::$answering = ['user' => $user->id, 'request' => (int) $request->getKey()];

        try {
            return $answer();
        } finally {
            self::$answering = $previous;
        }
    }

    // SCRUM-387: who answered it (accepted or rejected it), when someone did. Null for a request
    // closed by the system (superseded, made moot) or answered before this was recorded.
    public function respondedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by_id');
    }

    public function from()
    {
        return $this->morphTo();
    }

    // SCRUM-417: the person who sent it took it back (WithdrawOrganizationMemberApplicationAction) -- closed
    // like a request made moot (INCONSEQUENCIAL), flagged so whoever would have answered can be told why.
    public function wasWithdrawn(): bool
    {
        return (bool) ($this->data['withdrawn'] ?? false);
    }

    // SCRUM-513: the one rule for a rejection's reason (rejectionReasonPolicy()), read by the server's checks and sent to
    // the frontend (rejectReason on the request resources) so the dialog asks for exactly what the server wants.
    // These types keep the rejecter's reason as data.rejectionReason (rejectionReasonAttributes()), shown to both parties;
    // data.reason stays what it was -- why it was asked, or why it was closed.
    public const REJECTION_REASON_REQUIRED = [
        RequestTypeEnum::organizationCounsellorApplication->value,
        RequestTypeEnum::organizationMemberApplication->value,
        // SCRUM-526: a counsellor's or an organisation's verification -- they're told why, in the app and by email.
        RequestTypeEnum::counsellor->value,
        RequestTypeEnum::organization->value,
    ];

    // SCRUM-526: the two verification types, kept as one list for the messages that name them.
    public const VERIFICATION_TYPES = [
        RequestTypeEnum::counsellor->value,
        RequestTypeEnum::organization->value,
    ];

    public const REJECTION_REASON_OPTIONAL = [
        RequestTypeEnum::therapy->value,
        RequestTypeEnum::organizationCounsellorInvite->value,
        RequestTypeEnum::organizationMemberInvite->value,
    ];

    public const REJECTION_REASON_TYPES = [...self::REJECTION_REASON_REQUIRED, ...self::REJECTION_REASON_OPTIONAL];

    public const REASON_REQUIRED = 'required';

    public const REASON_OPTIONAL = 'optional';

    // SCRUM-513: whether rejecting this request needs a reason ('required'), may carry one ('optional'), or keeps none
    // (null). A refund needs one too, but keeps it itself (RespondToRefundRequestAction, a financial record).
    public function rejectionReasonPolicy(): ?string
    {
        return match (true) {
            $this->type === RequestTypeEnum::refund->value, in_array($this->type, self::REJECTION_REASON_REQUIRED, true) => self::REASON_REQUIRED,
            in_array($this->type, self::REJECTION_REASON_OPTIONAL, true) => self::REASON_OPTIONAL,
            default => null,
        };
    }

    // SCRUM-513: approving a refund (money goes back, for good) needs the administrator's reason; nothing else does.
    public function approvalReasonRequired(): bool
    {
        return $this->type === RequestTypeEnum::refund->value;
    }

    // SCRUM-513: the attributes that record a rejection's reason alongside its status -- none unless it's a rejection
    // with a reason, of a type that keeps one.
    public function rejectionReasonAttributes(string $status, ?string $reason): array
    {
        $reason = trim((string) $reason);

        if ($status !== RequestStatusEnum::rejected->value || $reason === '' || ! in_array($this->type, self::REJECTION_REASON_TYPES, true)) {
            return [];
        }

        return ['data' => array_merge($this->data ?? [], ['rejectionReason' => $reason])];
    }

    // SCRUM-392: the request types that ask a counsellor onto a therapy or a group.
    public const ASSISTANCE_TYPES = [RequestTypeEnum::therapy->value, RequestTypeEnum::groupTherapy->value];

    // SCRUM-389: an assistance request (a therapy's or a group's) is either an invitation to a
    // counsellor (`to` is the Counsellor) or a counsellor's own offer to help (from the Counsellor,
    // to the client or the group's creator -- a User). Named here, so nothing works it out again.
    public function isAssistanceOffer(): bool
    {
        return in_array($this->type, self::ASSISTANCE_TYPES, true)
            && $this->from_type === Counsellor::class
            && $this->to_type !== Counsellor::class;
    }

    // SCRUM-392: isAssistanceOffer() as a query -- $counsellor's own offers to help, any status.
    public function scopeWhereAssistanceOfferFrom($query, Counsellor $counsellor)
    {
        return $query->whereAssistanceOffer()->whereFrom($counsellor);
    }

    // SCRUM-500: isAssistanceOffer() as a query -- any counsellor's offers to help (CloseOpenOffersOnTherapyAction).
    public function scopeWhereAssistanceOffer($query)
    {
        return $query->whereIn('type', self::ASSISTANCE_TYPES)
            ->where('from_type', Counsellor::class)
            ->where('to_type', '!=', Counsellor::class);
    }

    // The counsellor an assistance request would add: the one invited, or the one offering.
    public function assistanceCounsellor(): ?Counsellor
    {
        if (! in_array($this->type, self::ASSISTANCE_TYPES, true)) {
            return null;
        }

        $counsellor = $this->isAssistanceOffer() ? $this->from : $this->to;

        return $counsellor instanceof Counsellor ? $counsellor : null;
    }

    // TT-4.11a/SCRUM-302: mirrors License::files() exactly -- introduced for identity-verification
    // document attachments (age/identity verification, SCRUM-289), always uploaded to the private
    // 'identity_documents' disk (never the public default), retrieved only through the dedicated
    // authorized route/action, never File::url/getUrlFor(). Generic on the Request model itself
    // (not type-specific) since nothing about the relation depends on `type`.
    public function files(): MorphToMany
    {
        return $this
            ->morphToMany(File::class, 'fileable', 'fileables')
            ->withTimestamps();
    }

    // TT-4.11b/SCRUM-303: tag-scoped, mirrors User::avatarFile()'s own withPivotValue() shape --
    // lets a re-submission simply ->sync() a new document in place of an old one (at most one
    // per request, per the fileables table's own unique(fileable_type, fileable_id, tag) index)
    // rather than managing the tag manually against the generic files() relation above.
    public function identityDocument(): MorphToMany
    {
        return $this->taggedFile(FileTagEnum::identityDocument);
    }

    public function to()
    {
        return $this->morphTo();
    }

    public function for()
    {
        return $this->morphTo();
    }

    // SCRUM-610: whether this request's ward (its `for`) has a guardian who may answer for them -- a guardianship that
    // counts (Guardianship::scopeActive()) while the ward is under 18 (User::isActiveGuardianOfMinor()). A date-of-birth
    // change waits on those guardians while there is one, and on an administrator otherwise (AdminRequestQueue), read
    // live each time: `to` is whichever guardian counted when it was made and is never re-checked, so a guardianship
    // ending, a guardian being suspended or the ward turning 18 moves it to the admin queue without anything rewriting it.
    public function wardHasGuardianWhileMinor(): bool
    {
        return $this->wardHasGuardianCache ??= $this->for_type === User::class
            && ($ward = $this->for) instanceof User
            && ! $ward->isAdult()
            && $ward->activeGuardianships()->exists();
    }

    private ?bool $wardHasGuardianCache = null;

    // SCRUM-610 (security L1): a date-of-birth change's `to`, only while that account is still an active guardian of the
    // ward, who is still a minor (User::isActiveGuardianOfMinor) -- otherwise null. What the request resources show as
    // its `to`: a guardian who no longer counts is never named, pending or answered.
    public function guardianTo(): ?User
    {
        $to = $this->to_type === User::class ? $this->to : null;
        $ward = $this->for_type === User::class ? $this->for : null;

        return $to instanceof User && $ward instanceof User && $to->isActiveGuardianOfMinor($ward) ? $to : null;
    }

    // SCRUM-610: wardHasGuardianWhileMinor() in SQL -- kept in step with it (the admin queue and its counts use this one).
    public function scopeWhereWardHasGuardianWhileMinor(Builder $query): Builder
    {
        return $query->where('requests.for_type', User::class)
            ->whereIn('requests.for_id', User::query()
                ->whereNotAdult()
                ->whereHas('guardians', fn ($query) => $query->active())
                ->select('users.id'));
    }

    public function scopeWhereFor($query, $for)
    {
        return $query->where(function ($q) use ($for) {

            $q->where('for_id', $for->id);
            $q->where('for_type', $for::class);
        });
    }

    public function scopeWhereTo($query, $to)
    {
        return $query->where(function ($q) use ($to) {

            $q->where('to_id', $to->id);
            $q->where('to_type', $to::class);
        });
    }

    // SCRUM-392: one request between $party and the other side, whichever way it was sent.
    public function scopeWhereToOrFrom($query, $party)
    {
        return $query->where(fn ($query) => $query->whereTo($party)->orWhere(fn ($query) => $query->whereFrom($party)));
    }

    // SCRUM-392: the pending counsellor invites and offers to help for a group (type groupTherapy).
    public function scopePendingGroupAssistance($query, GroupTherapy $group)
    {
        return $query->wherePending()->whereFor($group)->where('type', RequestTypeEnum::groupTherapy->value);
    }

    public function scopeWherePending($query)
    {
        return $query->where('status', RequestStatusEnum::pending->value);
    }

    // SCRUM-381: counsellors' requests for a safeguarding exception -- for one minor ($ward, stored
    // as data.wardId) and/or in one Therapy or GroupTherapy ($for), when given.
    public function scopeSafeguardingException($query, User|int|null $ward = null, $for = null)
    {
        return $query
            ->where('type', RequestTypeEnum::safeguardingException->value)
            ->when(! is_null($ward), fn ($query) => $query->where('data->wardId', $ward instanceof User ? $ward->id : $ward))
            ->when($for, fn ($query) => $query->whereFor($for));
    }

    // SCRUM-384: the id of the minor a safeguarding exception request is about (data.wardId), or
    // null (any other type, or no id stored).
    public function safeguardingWardId(): ?int
    {
        $wardId = $this->type === RequestTypeEnum::safeguardingException->value ? ($this->data['wardId'] ?? null) : null;

        return is_numeric($wardId) ? (int) $wardId : null;
    }

    // SCRUM-384: that minor, deleted accounts included -- the one a list preloaded
    // (PreloadRequestListAction, as `safeguardingWard`), otherwise looked up. Null when the account
    // is gone for good, or for any other type.
    public function safeguardingWard(): ?User
    {
        if ($this->relationLoaded('safeguardingWard')) {
            return $this->getRelation('safeguardingWard');
        }

        $wardId = $this->safeguardingWardId();

        return $wardId ? User::withTrashed()->find($wardId) : null;
    }

    // The ones still waiting for the super administrator.
    public function scopePendingSafeguardingException($query, User|int|null $ward = null, $for = null)
    {
        return $query->safeguardingException($ward, $for)->wherePending();
    }

    // The ones an admin's personal Requests list (RequestService::getRequests()) adds for them:
    // unaddressed requests nobody else would list. Unchanged by SCRUM-387.
    public const ADMIN_PERSONAL_LIST_TYPES = [
        RequestTypeEnum::dobChange->value,
        RequestTypeEnum::ageVerification->value,
        RequestTypeEnum::safeguardingException->value,
    ];

    // SCRUM-387: the requests waiting on an administrator that $viewer may see, of $types (default:
    // the whole queue, App\Support\AdminRequestQueue). Any status -- callers filter it. Matches
    // nothing for a non-admin, or for a type outside what the viewer may see.
    public function scopeAwaitingAdmin(Builder $query, User $viewer, ?array $types = null): Builder
    {
        return $query->ofAdminQueueTypes(array_values(array_intersect($types ?? AdminRequestQueue::types(), AdminRequestQueue::typesFor($viewer))));
    }

    // SCRUM-387: requests of these admin queue types that wait on an administrator, whoever is
    // looking (scopeAwaitingAdmin() adds that). A dob change only counts while its ward has no guardian who counts
    // (SCRUM-610, scopeWhereWardHasGuardianWhileMinor -- was: no `to`); every other queue type counts whoever its `to`
    // is. Matches nothing for no types.
    public function scopeOfAdminQueueTypes(Builder $query, array $types): Builder
    {
        $types = array_values(array_filter($types, fn (string $type) => AdminRequestQueue::includes($type)));

        if (! $types) {
            return $query->whereRaw('1 = 0');
        }

        $guardianFirst = AdminRequestQueue::whileNoGuardian($types);
        $anyRecipient = array_values(array_diff($types, $guardianFirst));

        return $query->where(function (Builder $query) use ($anyRecipient, $guardianFirst) {
            if ($guardianFirst) {
                $query->orWhere(fn (Builder $query) => $query->whereIn('type', $guardianFirst)
                    ->whereNot(fn (Builder $query) => $query->whereWardHasGuardianWhileMinor()));
            }

            if ($anyRecipient) {
                $query->orWhereIn('type', $anyRecipient);
            }
        });
    }

    // SCRUM-391: the pending requests a counsellor answers -- addressed to their counsellor profile
    // (a therapy or group invitation, a discussion invitation, a schedule proposal, a compensation offer), or to their
    // account about a group their counsellor profile created (a membership request, a counsellor's
    // offer to help). Matches on `to`, as EnsureUserCanRespondToRequestAction does. A dashboard view,
    // not the authority: a new request type a counsellor answers needs adding here too.
    public function scopeAwaitingCounsellor(Builder $query, Counsellor $counsellor): Builder
    {
        return $query->wherePending()->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query
                ->whereTo($counsellor)
                ->whereIn('type', [
                    RequestTypeEnum::therapy->value,
                    RequestTypeEnum::groupTherapy->value,
                    RequestTypeEnum::discussion->value,
                    RequestTypeEnum::sessionScheduleProposal->value,
                    // TT-7.11d1/SCRUM-473: featuring consent for a recognition.
                    RequestTypeEnum::counsellorRecognition->value,
                    // SCRUM-518: an organisation's compensation offer (or counter-offer) waiting on them.
                    RequestTypeEnum::organizationCounsellorCompensationChange->value,
                ]))
            ->orWhere(fn (Builder $query) => $query
                ->where('to_type', User::class)
                ->where('to_id', $counsellor->user_id)
                ->whereIn('type', [RequestTypeEnum::groupTherapyMembership->value, RequestTypeEnum::groupTherapy->value])
                ->where('for_type', GroupTherapy::class)
                ->whereIn('for_id', GroupTherapy::query()->select('id')->where('addedby_type', Counsellor::class)->where('addedby_id', $counsellor->id))));
    }

    // SCRUM-387: $user's own age verification, which another administrator must review.
    public function isOwnAgeVerificationOf(User $user): bool
    {
        return $this->type === RequestTypeEnum::ageVerification->value
            && $this->for_type === User::class
            && (int) $this->for_id === $user->id;
    }

    // SCRUM-387: whether $user raised this request themselves, or it is about them -- sent from their
    // account or their counsellor profile, or (a dob change / age verification) for their account.
    // An administrator may not answer their own: the point of the admin queue is an independent check.
    public function isOwnRequestOf(User $user): bool
    {
        $fromSelf = ($this->from_type === User::class && (int) $this->from_id === $user->id)
            || ($user->counsellor && $this->from_type === Counsellor::class && (int) $this->from_id === $user->counsellor->id);
        $aboutSelf = $this->for_type === User::class && (int) $this->for_id === $user->id;

        return $fromSelf || $aboutSelf;
    }

    // SCRUM-587 (M3): whether an administrator is too close to this request to answer it as one -- the one rule the admin
    // queue's answering (EnsureUserCanRespondToRequestAction), its rows and its counts use:
    //  - sent by or about one of their parties (AdminInvolvement::isParty: them, a ward, a counsellor profile of theirs or
    //    a ward's, a counsellor caring for them or a ward, that counsellor's account);
    //  - about an organisation they or a ward run, belong to or work with (AdminInvolvement::organizationIds -- an
    //    organisation's verification);
    //  - a refund paid by one of their parties, or of a payment for a therapy, group or session they aren't overseeing
    //    (AdminAuthority::over, deleted ones too). One erased from the database altogether is nobody's care any more and
    //    is judged by its parties only (otherwise no administrator at all could answer it -- as the support inbox does). A
    //    payment for something else (an organisation's bill or card) goes by the organisation rule.
    public function involvesAdmin(User $admin): bool
    {
        return $this->involvesAdminCache[$admin->id] ??= $this->computeInvolvesAdmin($admin);
    }

    // involvesAdmin()'s answers on this instance, by administrator: a list asks for each row more than once.
    private array $involvesAdminCache = [];

    private function computeInvolvesAdmin(User $admin): bool
    {
        if (AdminInvolvement::isParty($admin, $this->from_type, $this->from_id) || AdminInvolvement::isParty($admin, $this->for_type, $this->for_id)) {
            return true;
        }

        $organizations = AdminInvolvement::organizationIds($admin);
        if ($this->for_type === Organization::class && in_array((int) $this->for_id, $organizations, true)) {
            return true;
        }

        // SCRUM-589: the payment's own rule (Transaction::involvesAdmin) -- shared with the failed refunds list.
        return $this->type === RequestTypeEnum::refund->value
            && ($payment = $this->for) instanceof Transaction
            && $payment->involvesAdmin($admin);
    }

    // SCRUM-587 (M3 review, R2): the one rule for when an administrator sees a request only as "involved" and can't answer
    // it as one: a request waiting on an administrator (AdminRequestQueue::waitsOnAdmin -- a dob change addressed to a
    // guardian is that guardian's), not a safeguarding one (its own rule), not their own (their own keeps its own refusal
    // and is shown to them), and involving them. RequestResource masks by it on every route, and answering refuses by it.
    public function masksForAdmin(?User $viewer): bool
    {
        return (bool) $viewer?->isAdmin()
            && $this->type !== RequestTypeEnum::safeguardingException->value
            && AdminRequestQueue::waitsOnAdmin($this)
            && ! $this->isOwnRequestOf($viewer)
            && $this->involvesAdmin($viewer);
    }

    public function scopeOwnAgeVerificationOf(Builder $query, User $user): Builder
    {
        return $query
            ->where('type', RequestTypeEnum::ageVerification->value)
            ->where('for_type', User::class)
            ->where('for_id', $user->id);
    }

    public function scopeWhereType($query, $type)
    {
        return $query->where('type', $type);
    }

    // SCRUM-576: $counsellor's verification requests still waiting -- what revoking (RevokeCounsellorVerificationAction)
    // and verifying directly (SupersedePendingCounsellorVerificationRequestsAction) close.
    public function scopeWherePendingCounsellorVerificationFrom($query, Counsellor $counsellor)
    {
        return $query->whereFrom($counsellor)
            ->where('type', RequestTypeEnum::counsellor->value)
            ->wherePending();
    }

    public function scopeWhereFrom($query, $from)
    {
        return $query->where(function ($q) use ($from) {

            $q->where('from_id', $from->id);
            $q->where('from_type', $from::class);
        });
    }

    public function scopeOrWhereTo($query, $to)
    {
        return $query->orWhere(function ($q) use ($to) {

            $q->where('to_id', $to->id);
            $q->where('to_type', $to::class);
        });
    }

    public function scopeOrWhereFrom($query, $from)
    {
        return $query->orWhere(function ($q) use ($from) {

            $q->where('from_id', $from->id);
            $q->where('from_type', $from::class);
        });
    }
}

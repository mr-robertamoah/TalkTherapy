<?php

namespace App\Models;

use App\Actions\Recording\EraseUserSessionRecordingsAction;
use App\Actions\Star\RevokeStarsGivenByUserAction;
use App\Enums\ConstantsEnum;
use App\Enums\FileTagEnum;
use App\Enums\NotificationCategoryEnum;
use App\Enums\SuspensionScopeEnum;
use App\Events\SessionCheckRequestedEvent;
use App\Notifications\ConfirmNewEmailNotification;
use App\Notifications\VerifyEmailNotification;
use App\Support\Locales;
use App\Traits\HasGuardedDatabaseNotifications;
use App\Traits\HasTaggedFiles;
use Carbon\Carbon;
use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements HasLocalePreference, MustVerifyEmailContract
{
    use HasApiTokens, HasFactory, HasTaggedFiles, MustVerifyEmail, Notifiable, SoftDeletes;
    use HasGuardedDatabaseNotifications {
        HasGuardedDatabaseNotifications::notifications insteadof Notifiable;
    }

    // SCRUM-367/368: the columns cleared from a closed account once its retention period has passed
    // (AnonymiseClosedAccountAction) -- its personal details plus what would still tie the row to
    // them. /privacy's "How long we keep it" describes the same list in words; keep the two in step.
    public const ANONYMISED_ATTRIBUTES = [
        'firstName', 'lastName', 'otherNames', 'username', 'email', 'email_verified_at',
        'dob', 'dob_verified_at', 'gender', 'country', 'settings', 'remember_token',
        // SCRUM-35b
        'password_weak_reason', 'password_checked_at',
        // SCRUM-34
        'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'two_factor_last_used_step',
        // SCRUM-427
        'pending_email', 'pending_email_requested_at', 'pending_email_requested_by', 'pending_email_confirmed_at',
        'last_verified_email',
        // SCRUM-433
        'last_verified_email_at',
        // SCRUM-452: already cleared when the account was closed (User::booted); again here, in case.
        'google_id', 'google_linked_at',
        // SCRUM-479
        'locale',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'firstName',
        'lastName',
        'otherNames',
        'username',
        'gender',
        'settings',
        'country',
        'email',
        'password',
        'dob',
        'dob_verified_at',
        'email_verified_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // SCRUM-35b: only ever shown to the person themselves (UserResource).
        'password_weak_reason',
        'password_checked_at',
        // SCRUM-34: never serialized -- the secret only reaches its owner's setup screen, once.
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'two_factor_last_used_step',
        // SCRUM-427: only ever shown to the person themselves and to super administrators.
        'pending_email',
        'pending_email_requested_at',
        'pending_email_requested_by',
        'pending_email_confirmed_at',
        'last_verified_email',
        'last_verified_email_at',
        'session_version',
        // SCRUM-40: only the person's own profile shows these.
        'notification_channels',
        // SCRUM-452: the linked Google account's id is never serialized (and never mass assignable -- set with forceFill
        // by the sign-in flow only).
        'google_id',
        'google_linked_at',
        // SCRUM-479: the chosen language reaches the person's own pages as the shared `locale` prop, nowhere else (and
        // it's never mass assignable -- POST /locale and the sign-in carry-over set it with forceFill).
        'locale',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'dob' => 'datetime',
        'dob_verified_at' => 'datetime',
        'password' => 'hashed',
        'settings' => 'array',
        'notification_retention_days' => 'integer',
        'anonymised_at' => 'datetime',
        'password_checked_at' => 'datetime',
        'two_factor_secret' => 'encrypted',
        'two_factor_recovery_codes' => 'array',
        'two_factor_confirmed_at' => 'datetime',
        'pending_email_requested_at' => 'datetime',
        'pending_email_confirmed_at' => 'datetime',
        'last_verified_email_at' => 'datetime',
        // SCRUM-40
        'notification_channels' => 'array',
        'session_version' => 'integer',
        // SCRUM-452
        'google_linked_at' => 'datetime',
    ];

    public function getAgeAttribute()
    {
        return static::ageForDob($this->dob);
    }

    // SCRUM-456: whole years from the date of birth to today, signed -- a date of birth in the future (stored or imported
    // past the form's before:today) is age 0, never the size of the gap, so it can't count as an adult. Calendar dates in
    // the app's timezone (security review): any time of day on the value is dropped, so the birthday itself counts, and a
    // 29 February birthday comes round on 1 March in other years.
    public static function ageForDob(mixed $dob): int
    {
        if (! $dob) {
            return 0;
        }

        $born = $dob instanceof \DateTimeInterface ? $dob->format('Y-m-d') : Carbon::parse($dob)->toDateString();
        $today = now(config('app.timezone'))->toDateString();

        // Compared as Y-m-d strings: the year gap, less one if this year's birthday (month-day) hasn't come yet.
        $years = (int) substr($today, 0, 4) - (int) substr($born, 0, 4) - (substr($today, 5) < substr($born, 5) ? 1 : 0);

        return max(0, $years);
    }

    public function routeNotificationForMail()
    {
        return [
            $this->email => $this->name,
        ];
    }

    // SCRUM-479: the language their notifications and mail are written in (queued ones too: Laravel takes it when they
    // are sent) -- only an enabled one; otherwise the app's default, English.
    public function preferredLocale(): ?string
    {
        return Locales::isEnabled($this->locale) ? $this->locale : null;
    }

    public function routeNotificationForBroadcast()
    {
        return new PrivateChannel("users.{$this->id}");
    }

    public function getNameAttribute()
    {
        // SCRUM-367: an erased closed account (AnonymiseClosedAccountAction) has no name left.
        if ($this->anonymised_at) {
            return ConstantsEnum::deletedUserLabel->value;
        }

        return constructName(
            $this->firstName,
            $this->lastName,
            $this->otherNames,
        );
    }

    public function likes()
    {
        return $this->hasMany(Like::class);
    }

    // SCRUM-182/TT-10.6: tagged fileables pivot, same pattern as Counsellor::avatarFile() (TT-10.2)
    // and Organization::logoFile() (TT-10.4) -- withPivotValue (not the similarly-named,
    // nonexistent wherePivotValue) constrains reads AND auto-populates the tag column on
    // attach()/sync(). UserResource is only ever built singly (the shared Inertia auth-user
    // prop), never via ::collection(), so this carries no N+1 exposure the way Counsellor's did.
    public function avatarFile(): MorphToMany
    {
        return $this->taggedFile(FileTagEnum::avatar);
    }

    public function getAvatarAttribute(): ?File
    {
        return $this->avatarFile->first();
    }

    // SCRUM-357: the identity a presence channel shows for this user -- never the real id, which
    // anyone signed in can resolve through /api/users. Laravel's Pusher/Reverb broadcaster asks for
    // this inside the /broadcasting/auth request, so it is scoped to the channel being joined
    // (`channel_name`): the same person gets a different key in every channel, so being in two
    // channels never links an anonymous member of one to a named member of another (code review).
    // A keyed hash: stable per channel (a browser recognises itself), not reversible.
    public function getAuthIdentifierForBroadcasting(): string
    {
        return $this->broadcastKeyFor((string) request('channel_name'));
    }

    public function broadcastKeyFor(string $channelName): string
    {
        return substr(hash_hmac('sha256', "presence:{$channelName}:user:{$this->id}", (string) config('app.key')), 0, 24);
    }

    public function guardians()
    {
        return $this->hasMany(Guardianship::class, 'ward_id');
    }

    // SCRUM-34: on once set up and confirmed with a code. Never decrypts the secret: this runs on every page, and
    // reading it would fail every page for the person if the app key were ever changed without keeping the old one.
    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->getRawOriginal('two_factor_secret') !== null;
    }

    // SCRUM-423: a change that ends the account's other sessions (EndStaleSessions::fingerprint -- the password or the
    // two-factor state) tells its open pages to check whether they're still signed in.
    // SCRUM-452 (security review): an account made with Google has no password -- '' rather than null to everything that
    // reads it (hash checks fail on an empty hash; the session and remember-me checks hash it without PHP's null warnings,
    // which a later PHP turns into errors).
    public function getAuthPassword(): string
    {
        return (string) $this->password;
    }

    // SCRUM-455: an account made with Google may have none (users.password is nullable).
    public function hasPassword(): bool
    {
        return filled($this->getRawOriginal('password'));
    }

    // SCRUM-574 (SCRUM-573): waiting for its owner to set a password from an administrator's emailed invite -- an address
    // to send to, never verified, no password, no Google sign-in, not closed. Read from the account's state, not from who
    // made it: any password-less, unverified account with an email matches (in practice only the ones an administrator
    // created -- sign-up always sets a password or a Google account). Sending one an invite is harmless either way: it
    // only lets whoever holds that address set the password, which a password reset to it could do too.
    public function awaitingInvite(): bool
    {
        return filled($this->email) && ! $this->hasVerifiedEmail() && ! $this->hasPassword() && blank($this->google_id) && ! $this->trashed();
    }

    // SCRUM-576: awaitingInvite() in SQL, for a list that needs only the yes/no (the people picker) -- so the columns
    // it reads (the password hash among them) are never loaded. Keep the two the same.
    public const AWAITING_INVITE_SQL = "(users.email is not null and trim(users.email) <> '' and users.email_verified_at is null"
        ." and (users.password is null or trim(users.password) = '') and (users.google_id is null or trim(users.google_id) = '')"
        .' and users.deleted_at is null)';

    // Adds `invite_pending` (1 or 0) to the selected columns.
    public function scopeAddSelectInvitePending($query)
    {
        return $query->selectRaw(self::AWAITING_INVITE_SQL.' as invite_pending');
    }

    // SCRUM-577: what an admin list shows of someone's age, never the date of birth itself -- `no_dob`, `adult` or `minor`
    // (isAdult()'s rule). resources/js/Support/ageBands.js labels them.
    public function ageBand(): string
    {
        if (! $this->dob) {
            return 'no_dob';
        }

        return $this->isAdult() ? 'adult' : 'minor';
    }

    // SCRUM-455: whether the account could still be got into without its Google account -- a password, or a verified
    // email to set one through. Account recovery lets go of Google only when it can.
    public function canSignInWithoutGoogle(): bool
    {
        return $this->hasPassword() || ($this->email && $this->hasVerifiedEmail());
    }

    // SCRUM-456: connected to Google, and Google is the only way in -- account recovery leaves that link alone
    // (ResetTwoFactorAction), so whoever holds the Google account alone gets in afterwards.
    public function signsInOnlyWithGoogle(): bool
    {
        return filled($this->google_id) && ! $this->canSignInWithoutGoogle();
    }

    // SCRUM-455: lets go of the connected Google account (filled only -- the caller saves, with whatever else changes).
    public function forgetGoogle(): static
    {
        return $this->forceFill(['google_id' => null, 'google_linked_at' => null]);
    }

    protected static function booted(): void
    {
        // SCRUM-427: when a verified address stops being one (removed, replaced, or unticked), remember it: a new address
        // still waits, and it's still warned (with "This wasn't me").
        static::saving(function (User $user) {
            $was = $user->getOriginal('email');
            $wasVerified = $user->getOriginal('email_verified_at') !== null;

            // Never on a closed account being anonymised (security review: it would write the address back).
            if ($user->exists && $was && $wasVerified && ! $user->anonymised_at && ($user->isDirty('email') || $user->email_verified_at === null)) {
                $user->last_verified_email = $was;
                // SCRUM-433: and when -- "This wasn't me" only puts a recently remembered address back.
                $user->last_verified_email_at = now();
            }
        });

        // SCRUM-36: closing an account deletes its journal at once (soft delete of the account, or the force delete's
        // cascade) -- nothing needs it while the account waits to be anonymised, and there is no restore.
        static::deleting(function (User $user) {
            $user->journalEntries()->delete();

            // SCRUM-472 (security review L2): the stars they gave by liking and commenting go, and their name comes off
            // every other star they gave.
            RevokeStarsGivenByUserAction::new()->onAccountClosed($user);

            // SCRUM-493 (TT-3.4f): every session recording they were in is withdrawn and deleted (the other person's access
            // with it) -- a counsellor's under an open complaint only once the complaint lets it go. Not on a force delete:
            // it would write withdraw rows the delete then can't get past (their foreign key restricts).
            if (! $user->isForceDeleting()) {
                EraseUserSessionRecordingsAction::new()->execute($user);
            }

            // SCRUM-452: and lets go of its Google account at once, so that Google account can sign up afresh (the id is
            // unique) and never signs in to a closed account. A soft delete saves only deleted_at, hence its own update.
            // Straight to the row, whatever this instance was loaded with (security review: one loaded before the link
            // was made would skip it), and without saving anything else a caller left changed on it.
            if (! $user->isForceDeleting()) {
                static::query()->withTrashed()->whereKey($user->getKey())->update(['google_id' => null, 'google_linked_at' => null]);
                $user->setRawAttributes([...$user->getAttributes(), 'google_id' => null, 'google_linked_at' => null], true);
            }
        });

        static::updated(function (User $user) {
            if ($user->wasChanged(['password', 'two_factor_confirmed_at', 'session_version'])) {
                SessionCheckRequestedEvent::after($user->id);
            }
        });
    }

    // SCRUM-427: when a confirmed new address becomes the account's (null when none is confirmed and waiting).
    public function pendingEmailEffectiveAt(): ?\Illuminate\Support\Carbon
    {
        return $this->pending_email && $this->pending_email_confirmed_at
            ? $this->pending_email_confirmed_at->copy()->addHours((int) config('auth.email_change_wait_hours'))
            : null;
    }

    // SCRUM-427: the address an email change must be protected for -- the current one when verified, else the last one
    // that was verified -- or null when there's none (then a confirmed change applies at once).
    // SCRUM-431: however long ago (it was 30 days -- unticking "verified" and waiting them out skipped the wait). Once a
    // new address is verified, that one is protected instead.
    public function protectedEmail(): ?string
    {
        return $this->email && $this->email_verified_at ? $this->email : $this->last_verified_email;
    }

    // SCRUM-433/434: whether the remembered address was remembered within auth.email_stop_restore_days -- the one test
    // for "This wasn't me" putting it back, the download alert reaching it, and its warnings keeping their stop link.
    // No date (remembered before SCRUM-433) is never recent.
    public function lastVerifiedEmailIsRecent(): bool
    {
        return (bool) $this->last_verified_email_at?->gte(now()->subDays((int) config('auth.email_stop_restore_days')));
    }

    // SCRUM-434: whether the address warnings go to is a remembered one that isn't recent -- "This wasn't me" wouldn't
    // put it back, and its mailbox may be someone else's now, so it gets a warning with nothing to act on
    // (EmailChangedNotification $stale). Never the account's own current address, verified or not (code review: an
    // address unticked by the team is remembered, but still the account's).
    public function protectedEmailIsStale(): bool
    {
        if (($this->email && $this->email_verified_at) || ! $this->last_verified_email) {
            return false;
        }

        if ($this->email && mb_strtolower($this->email) === mb_strtolower($this->last_verified_email)) {
            return false;
        }

        return ! $this->lastVerifiedEmailIsRecent();
    }

    // SCRUM-432 (security review): the verified address a change replaced within the last auth.email_stop_restore_days
    // -- told of a data download as well, since it may be the owner's -- unless another account has verified it since.
    public function recentlyReplacedEmail(): ?string
    {
        $previous = $this->last_verified_email;

        if (! $previous || mb_strtolower($previous) === mb_strtolower((string) $this->email) || ! $this->lastVerifiedEmailIsRecent()) {
            return null;
        }

        return self::query()->whereKeyNot($this->id)->where('email', $previous)->whereNotNull('email_verified_at')->exists() ? null : $previous;
    }

    // SCRUM-431: where the warnings (and their "This wasn't me" link) go -- the protected address, unless it's a
    // remembered one that another account now has and has verified: that stranger mustn't be able to stop the change and
    // scramble the password. Verified only (security review: else an intruder registers an account with the remembered
    // address, unverified, and every warning is silenced). The change still waits (protectedEmail() decides that).
    public function protectedEmailRecipient(): ?string
    {
        $protected = $this->protectedEmail();

        if ($protected && $protected !== $this->email
            && static::query()->whereKeyNot($this->id)->where('email', $protected)->whereNotNull('email_verified_at')->exists()) {
            Log::notice('Email change warning not sent: the remembered address is another account\'s', ['user_id' => $this->id]);

            return null;
        }

        return $protected;
    }

    // SCRUM-427: what the links of the waiting change carry -- bound to its address and to when it was asked for.
    public function pendingEmailHash(): ?string
    {
        return $this->pending_email ? ConfirmNewEmailNotification::hashOf($this->pending_email, $this->pending_email_requested_at) : null;
    }

    public function clearPendingEmail(): void
    {
        $this->forceFill(['pending_email' => null, 'pending_email_requested_at' => null, 'pending_email_requested_by' => null, 'pending_email_confirmed_at' => null])->save();
    }

    // SCRUM-40 (TT-5.5): whether they want $category's notifications by $channel ('mail' or 'database') -- yes unless
    // they switched it off.
    public function wantsNotification(NotificationCategoryEnum $category, string $channel): bool
    {
        return ($this->notification_channels[$category->value][$channel] ?? true) !== false;
    }

    // SCRUM-37: the outcome check-ins sent to them (as a therapy's client).
    public function outcomeCheckIns(): HasMany
    {
        return $this->hasMany(OutcomeCheckIn::class, 'client_user_id');
    }

    // SCRUM-445: the person's own attendance at in-person sessions.
    public function sessionAttendances(): HasMany
    {
        return $this->hasMany(SessionAttendance::class);
    }

    // SCRUM-36: the person's private journal -- read only through here, by its writer.
    public function journalEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class);
    }

    // SCRUM-424: a reset of their two-factor sign-in by the team that is still waiting to apply (at most one).
    public function pendingTwoFactorReset(): HasOne
    {
        return $this->hasOne(TwoFactorReset::class)->whereNull('applied_at')->whereNull('cancelled_at');
    }

    // SCRUM-34: two-factor sign-in fully off -- the one place that does it (the person, or a super admin's reset). A
    // new remember-me token too, and the session fingerprint changes (EndStaleSessions): signed out elsewhere.
    public function turnOffTwoFactor(): void
    {
        $this->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_used_step' => null,
            'remember_token' => Str::random(60),
        ])->save();
    }

    public function isAdult()
    {
        return $this->age >= 18;
    }

    // TT-4.10c/SCRUM-292: mirrors getAgeAttribute()/isAdult()'s own math exactly, but for a
    // CANDIDATE dob that isn't (yet) saved on any User instance -- EnsureDobChangeIsAllowedAction
    // needs to compare "would this dob edit flip the person's adult status" without instantiating
    // a throwaway model or duplicating the age calculation a third time.
    public static function isAdultForDob(?string $dob): bool
    {
        return static::ageForDob($dob) >= 18;
    }

    public function isGuardianOf(User $user)
    {
        return $this->wards()->where('ward_id', $user->id)->exists();
    }

    // SCRUM-313: whether this user is one of $ward's guardians that count (active) -- the guardians whose video consent
    // lets them in.
    public function isActiveGuardianOf(User $ward): bool
    {
        return $ward->activeGuardianships()->where('guardianship.guardian_id', $this->id)->exists();
    }

    // SCRUM-609: what a guardian's access to a ward's therapies, groups and their notices rests on -- a guardianship that
    // counts (isActiveGuardianOf()) of a ward who is still a minor. A guardianship row stays after the ward turns 18, and
    // an adult is nobody's ward (as PaymentHistoryController::ward and TherapyTrait::isGuardianOfItsMinorClient treat them).
    public function isActiveGuardianOfMinor(User $ward): bool
    {
        return ! $ward->isAdult() && $this->isActiveGuardianOf($ward);
    }

    // SCRUM-609: the accounts told about this person as their guardians -- their guardians that count
    // (activeGuardianUsers()), and none once they are an adult.
    public function guardiansWhileMinor(): Collection
    {
        return $this->isAdult() ? new Collection : $this->activeGuardianUsers()->get();
    }

    // SCRUM-288: the ward's guardianships that count (Guardianship::scopeActive()). $exceptGuardianIds
    // leaves those guardians out; $lock makes it a locking read (see hasActiveGuardian()).
    public function activeGuardianships(array $exceptGuardianIds = [], bool $lock = false)
    {
        return $this->guardians()->active($exceptGuardianIds, $lock);
    }

    private ?bool $hasActiveGuardianCache = null;

    // Memoised on this model instance: every write in a therapy asks it, and a request's user is one
    // instance. $fresh (or leaving guardians out) re-reads, as a locking read (shared), so inside a
    // transaction it sees what other transactions have committed -- under REPEATABLE READ a plain
    // read could still answer from the transaction's first snapshot -- and holds it until commit.
    public function hasActiveGuardian(bool $fresh = false, array $exceptGuardianIds = []): bool
    {
        if ($fresh || $exceptGuardianIds) {
            $has = $this->activeGuardianships($exceptGuardianIds, lock: true)->first(['guardianship.id']) !== null;

            if (! $exceptGuardianIds) {
                $this->hasActiveGuardianCache = $has;
            }

            return $has;
        }

        return $this->hasActiveGuardianCache ??= $this->activeGuardianships()->exists();
    }

    // SCRUM-288: the one pause rule -- a minor (no date of birth counts as one) with no active
    // guardian can read their therapies but not act in them. Adults are answered without a query.
    // SCRUM-589: an administrator is not exempt (one acting as a client is treated like anyone).
    // $exceptGuardianIds: would they be paused without these guardians (asked before one stops
    // counting, and to tell whether one coming back resumed them).
    // SCRUM-381: nor is a minor covered by a super administrator's safeguarding exception, checked
    // only once the guardian check has failed (most minors have a guardian: no extra query).
    public function isPausedForMissingGuardian(bool $fresh = false, array $exceptGuardianIds = []): bool
    {
        if (! $this->lacksGuardianCover($fresh, $exceptGuardianIds)) {
            return false;
        }

        return ! $this->hasActiveSafeguardingException($fresh || (bool) $exceptGuardianIds);
    }

    // SCRUM-382 review: the one "no guardian cover" rule, whether or not a safeguarding exception
    // stands in -- a minor (no date of birth counts as one) with no active guardian. SCRUM-589:
    // administrators included -- one with an under-18 date of birth is a minor like anyone else.
    // isPausedForMissingGuardian() is this minus any exception in force; granting one and its
    // reminder ask this directly.
    public function lacksGuardianCover(bool $fresh = false, array $exceptGuardianIds = []): bool
    {
        if ($this->isAdult()) {
            return false;
        }

        return ! $this->hasActiveGuardian($fresh, $exceptGuardianIds);
    }

    public function safeguardingExceptions()
    {
        return $this->hasMany(SafeguardingException::class, 'ward_id');
    }

    // false: none was in force when last read. Otherwise the end of the one that was -- so a reused
    // instance stops counting it the moment it runs out, without another query.
    private \DateTimeInterface|false|null $activeSafeguardingExceptionEndsAt = null;

    // SCRUM-381: memoised like hasActiveGuardian(); $fresh re-reads as a locking read (shared).
    public function hasActiveSafeguardingException(bool $fresh = false): bool
    {
        if ($fresh || is_null($this->activeSafeguardingExceptionEndsAt)) {
            $query = $this->safeguardingExceptions()->active();
            $row = ($fresh ? $query->sharedLock() : $query)->orderByDesc('ends_at')->first(['id', 'ends_at']);
            $this->activeSafeguardingExceptionEndsAt = $row?->ends_at ?? false;
        }

        return $this->activeSafeguardingExceptionEndsAt !== false && now()->lt($this->activeSafeguardingExceptionEndsAt);
    }

    // SCRUM-382 review: the memo above only re-checks the clock, so an exception ended early (or a
    // new one granted) on another instance -- or on this one, by an action holding it -- isn't seen
    // until it is re-read. The actions that grant or end one call this on any instance they were
    // handed, like forgetActiveSuspension().
    public function forgetSafeguardingException(): static
    {
        $this->activeSafeguardingExceptionEndsAt = null;

        return $this;
    }

    // SCRUM-500: fills the memo lacksGuardianCover() reads (active guardian) for many people at once -- a
    // list asking Therapy::acceptsOffersFrom() per row (ResolveTherapyCardStateAction) runs at most one query, whatever
    // the page size. The same queries as the per-person methods, by ward. Adults are skipped: the rule answers them
    // without a query. Every instance is primed, the same person loaded twice included (review nit 1); memos already
    // filled are kept.
    public static function primeGuardianCover(iterable $users): void
    {
        $minors = collect($users)->filter(fn ($user) => $user instanceof self && ! $user->isAdult())->values();

        if ($minors->isEmpty()) {
            return;
        }

        $ids = $minors->pluck('id')->unique()->values()->all();
        $guarded = Guardianship::query()->whereIn('ward_id', $ids)->active()->pluck('ward_id')->map(fn ($id) => (int) $id)->flip();

        foreach ($minors as $minor) {
            $minor->hasActiveGuardianCache ??= $guarded->has((int) $minor->id);
        }
    }

    // SCRUM-500 (review nit 4): the accounts of this ward's guardians that count (activeGuardianships()).
    public function activeGuardianUsers()
    {
        return self::query()->whereIn('id', $this->activeGuardianships()->select('guardianship.guardian_id'));
    }

    public function wards()
    {
        return $this->hasMany(Guardianship::class, 'guardian_id');
    }

    private ?Collection $wardIdsCache = null;

    // SCRUM-362: memoised -- Report::involves() asks it for every row of an admin's report list.
    public function wardIds(): Collection
    {
        return $this->wardIdsCache ??= $this->wards()->pluck('ward_id');
    }

    public function comments()
    {
        return $this->hasMany(Comment::class);
    }

    public function administrator()
    {
        return $this->hasOne(Administrator::class);
    }

    public function administeredOrganizations()
    {
        return $this->belongsToMany(Organization::class, 'organization_admins')
            ->withPivot(['role'])
            ->withTimestamps();
    }

    public function organizationMemberships()
    {
        return $this->hasMany(OrganizationMember::class);
    }

    public function isAdminOf(Organization $organization): bool
    {
        return $this->administeredOrganizations()->whereKey($organization->id)->exists();
    }

    private ?bool $isSuperAdminCache = null;

    public function isSuperAdmin()
    {
        return $this->isSuperAdminCache ??= $this
            ->administrator()
            ->whereSuperAdmin()
            ->exists();
    }

    public function addedHowTos()
    {
        return $this->hasMany(HowTo::class);
    }

    public function addedHowToSteps()
    {
        return $this->hasMany(HowToStep::class);
    }

    private ?bool $isAdminCache = null;

    // Memoised: list resources ask it once per row (SCRUM-362 review).
    public function isAdmin()
    {
        return $this->isAdminCache ??= $this->administrator()->exists();
    }

    // SCRUM-609: as a guardian -- an active guardian (isActiveGuardianOfMinor()) of the group's creator, while that
    // creator is a minor. Was any guardianship row at all, which stays after the ward turns 18.
    public function isGuardianOfAUserFor(GroupTherapy $groupTherapy)
    {
        return $groupTherapy->addedby_type === User::class &&
            $groupTherapy->addedby &&
            $this->isActiveGuardianOfMinor($groupTherapy->addedby);
    }

    public function isNotAdmin()
    {
        return ! $this->isAdmin();
    }

    public function addedLinks()
    {
        return $this->morphMany(Link::class, 'addedby');
    }

    public function addedLanguages()
    {
        return $this->morphMany(Language::class, 'addedby');
    }

    public function addedFiles()
    {
        return $this->morphMany(File::class, 'addedby');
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

    public function sentMessages()
    {
        return $this->morphMany(Message::class, 'from');
    }

    public function receivedMessages()
    {
        return $this->morphMany(Message::class, 'to');
    }

    public function alerts()
    {
        return $this->hasMany(Alert::class);
    }

    public function addedTherapies()
    {
        return $this->morphMany(Therapy::class, 'addedby');
    }

    public function addedGroupTherapies()
    {
        return $this->morphMany(GroupTherapy::class, 'addedby');
    }

    // The groups this user is a member of now (SCRUM-73: not the ones they left).
    public function groupTherapies()
    {
        return $this->groupTherapyMembershipRelation('groupTherapies')->wherePivotNull('left_at');
    }

    // SCRUM-73: every group this user has ever been a member of, the ones they left included.
    public function allGroupTherapyMemberships()
    {
        return $this->groupTherapyMembershipRelation('allGroupTherapyMemberships');
    }

    // Named explicitly: belongsToMany() otherwise guesses the relation name from its caller.
    private function groupTherapyMembershipRelation(string $name)
    {
        return $this->belongsToMany(GroupTherapy::class, 'group_therapy_user', 'user_id', 'group_therapy_id', relation: $name)
            ->withPivot(['background_story', 'anonymous', 'left_at'])
            ->withTimestamps();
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

    public function counsellor()
    {
        return $this->hasOne(Counsellor::class);
    }

    // SCRUM-359 ---------------------------------------------------------------------------------

    public function suspensions()
    {
        return $this->hasMany(Suspension::class)->latest('id');
    }

    private array $activeSuspensionCache = [];

    // The suspension in force that covers $scope (an account suspension covers both), memoised on
    // this model instance (a request's user is one instance): the middleware and the guards ask on
    // every request.
    public function activeSuspension(SuspensionScopeEnum $scope = SuspensionScopeEnum::account): ?Suspension
    {
        // Re-read if the cached one has since run out (a long-lived instance, e.g. in tests).
        $cached = $this->activeSuspensionCache[$scope->value] ?? null;
        if (! array_key_exists($scope->value, $this->activeSuspensionCache) || ($cached && ! $cached->isActive())) {
            $this->activeSuspensionCache[$scope->value] = Suspension::query()
                ->where('user_id', $this->id)
                ->active()
                ->covering($scope)
                ->orderByRaw("scope = 'account' desc")
                ->orderByRaw('ends_at is null desc')
                ->orderByDesc('ends_at')
                ->first();
        }

        return $this->activeSuspensionCache[$scope->value];
    }

    public function forgetActiveSuspension(): static
    {
        $this->activeSuspensionCache = [];

        return $this;
    }

    // SCRUM-586 --------------------------------------------------------------------------------

    public function termsAcceptances()
    {
        return $this->hasMany(TermsAcceptance::class);
    }

    // Whether they have agreed to $version of the Terms of service, memoised on this instance per version (the
    // middleware asks on every request). App\Support\TermsOfService is the way in; it keeps this in step when it records.
    private array $acceptedTermsCache = [];

    public function hasAcceptedTerms(string $version): bool
    {
        return $this->acceptedTermsCache[$version] ??= $this->termsAcceptances()->where('version', $version)->exists();
    }

    public function rememberAcceptedTerms(string $version): static
    {
        $this->acceptedTermsCache[$version] = true;

        return $this;
    }

    // Either scope -- an account suspension first.
    public function anyActiveSuspension(): ?Suspension
    {
        return $this->activeSuspension(SuspensionScopeEnum::counsellor);
    }

    public function isAccountSuspended(): bool
    {
        return (bool) $this->activeSuspension(SuspensionScopeEnum::account);
    }

    public function isSuspendedAsCounsellor(): bool
    {
        return (bool) $this->activeSuspension(SuspensionScopeEnum::counsellor);
    }

    public function isNotVerifiedCounsellor()
    {
        return ! $this->isVerifiedCounsellor();
    }

    public function isNotCounsellor()
    {
        return ! $this->isCounsellor();
    }

    // SCRUM-31: currently verified (Counsellor::isVerified()).
    public function isVerifiedCounsellor()
    {
        return (bool) $this->counsellor?->isVerified();
    }

    public function addedPosts()
    {
        return $this->morphMany(Post::class, 'addedby');
    }

    public function addedReports()
    {
        return $this->morphMany(Report::class, 'addedby');
    }

    public function isCounsellor()
    {
        return $this->counsellor()->exists();
    }

    public function scopeWhereWaitingForAlert($query)
    {
        return $query
            ->whereHas('alerts', function ($query) {
                $query->whereWaiting();
            });
    }

    public function scopeWhereSuperAdmin($query)
    {
        return $query
            ->whereHas('administrator', function ($query) {
                $query->whereSuperAdmin();
            });
    }

    // Used to pick admins to alert. SCRUM-359: never one whose account is suspended -- they
    // can't act on it.
    public function scopeWhereAdmin($query)
    {
        return $query
            ->whereHas('administrator')
            ->whereNotAccountSuspended();
    }

    // SCRUM-382 review: isPausedForMissingGuardian() as a query, for lists -- no date of birth or one
    // under 18 (SCRUM-589: administrators too), no active guardian and no safeguarding exception in force. The
    // date filter only narrows it: callers still drop anyone isAdult() says is an adult.
    public function scopeWherePausedForMissingGuardian($query)
    {
        $adultFrom = now()->subYears(18)->toDateString();

        return $query
            ->where(fn ($q) => $q->whereNull('dob')->orWhere('dob', '>', $adultFrom))
            ->whereDoesntHave('guardians', fn ($q) => $q->active())
            ->whereDoesntHave('safeguardingExceptions', fn ($q) => $q->active());
    }

    // SCRUM-500 (review L1): 18 or over the way isAdult() counts it -- the negation of whereNotAdult(). NoOverflow, so on
    // 29 February "18 years ago" is 28 February, not 1 March (someone born on 1 March isn't 18 until then).
    public function scopeWhereAdult($query)
    {
        return $query->where(fn ($q) => $q->whereNotNull('dob')
            ->whereDate('dob', '<=', now()->subYearsNoOverflow(18)->toDateString()));
    }

    // SCRUM-443: under 18 the way isAdult() counts it -- no date of birth, or born less than 18 years ago.
    public function scopeWhereNotAdult($query)
    {
        return $query->where(fn ($q) => $q->whereNull('dob')
            ->orWhereDate('dob', '>', now()->subYearsNoOverflow(18)->toDateString()));
    }

    // SCRUM-609: $guardian's wards as isActiveGuardianOfMinor() counts them -- under 18, through a guardianship that
    // counts (Guardianship::scopeActive()).
    public function scopeWhereMinorWardOf($query, User $guardian)
    {
        return $query->whereNotAdult()
            ->whereHas('guardians', fn ($query) => $query->where('guardianship.guardian_id', $guardian->id)->active());
    }

    public function scopeWhereNotAccountSuspended($query)
    {
        return $query->whereDoesntHave('suspensions', fn ($q) => $q->active()->where('scope', SuspensionScopeEnum::account->value));
    }

    public function scopeWhereWard($query, User $user)
    {
        return $query
            ->whereHas('wards', function ($query) use ($user) {
                $query->where('ward_id', $user->id);
            });
    }

    public function sendEmailVerificationNotification()
    {
        // SCRUM-400 (found there): an account made with a username only has no address to verify -- the
        // job used to fail on an empty address (and, run synchronously, failed the sign-up).
        if (blank($this->email)) {
            return;
        }

        $this->notify(new VerifyEmailNotification);
    }

    // Mirrors Counsellor::hasPendingRequestFor()/doesNotHavePendingRequestFor(). The to/from
    // alternation must be grouped -- `->whereTo($this)->orWhereFrom($this)` un-grouped makes
    // orWhereFrom() a top-level OR, unscoped from `wherePending()`/`whereFor($model)`, so it
    // would match ANY request the user has ever sent (any status, any target), not just a
    // pending one for this specific model.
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
}

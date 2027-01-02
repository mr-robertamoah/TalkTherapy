<?php

namespace App\Actions\User;

use App\Actions\Action;
use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Actions\File\DeleteAttachedFilesAction;
use App\Actions\Recording\EraseUserSessionRecordingsAction;
use App\Actions\Star\RevokeStarsGivenByUserAction;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\SafetyFlagNoticeStateEnum;
use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\Counsellor;
use App\Models\GuardianPaymentAsk;
use App\Models\HelpRequest;
use App\Models\OutcomeCheckIn;
use App\Models\PushSubscription;
use App\Models\Request;
use App\Models\SafeguardingException;
use App\Models\SafetyFlag;
use App\Models\SafetyFlagEvent;
use App\Models\SafetyFlagNote;
use App\Models\SessionEndReview;
use App\Models\Therapy;
use App\Models\TwoFactorReset;
use App\Models\User;
use App\Notifications\ClientAccessPausedNotification;
use App\Notifications\ClientAccessResumedNotification;
use App\Notifications\CounsellorUnavailableNotification;
use App\Notifications\GroupTherapyMemberLeftNotification;
use App\Notifications\GuardianSafetyNoticeNotification;
use App\Notifications\HelpTherapyInviteNotification;
use App\Notifications\SessionScheduleProposalRejectedNotification;
use App\Notifications\TherapyContinuationNotification;
use App\Support\WardRef;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// SCRUM-367 (user decision 2026-11-01): a closed account's personal details are erased once its
// retention period has passed. What goes:
//  - on the account: names, username, email, date of birth, gender, country, preferences, photo
//    (and the password, replaced with a random one), and its link to a Google account (SCRUM-452 -- already
//    cleared when the account was closed, User::booted; again here, in case);
//  - its counsellor profile, if any: name, email, phone, about, photo and cover (the profile row
//    itself is purged after its own grace period, SCRUM-134);
//  - its age and date-of-birth requests: the dates of birth in them, and any identity document
//    still attached (a pending request's scan is otherwise never swept);
//  - its notifications, password-reset token and API tokens, and the link from visit records to the account;
//  - the support messages it sent (SCRUM-584) -- signed in, or as a guest from its address once verified -- with their
//    history and the administrators' replies to them. What an
//    administrator did on other people's support messages (handled, reopened, replied) stays, still pointing at the
//    account like other audit records -- shown as "Deleted user" once its name is gone;
//  - the reasons on its safeguarding exceptions and on counsellors' requests for one (SCRUM-381);
//  - the free text of safety flags about it -- reasons, notes, outcome (SCRUM-32) -- and its name in its
//    guardians' safety notices;
//  - its name in its counsellors' pause, resume and continuation notices (SCRUM-384), and in the
//    "a member left your group" notices (SCRUM-73), found by WardRef.
//  - the one-line note on its urgent help requests, and an administrator's close note on them
//    (SCRUM-33; the chats themselves follow their own one-year retention).
//  - its journal (SCRUM-36) -- already deleted when the account was closed (User::booted); again here, in case.
//  - the answers, score and level of its outcome check-ins (SCRUM-37) -- the counsellor's record keeps that one was
//    sent and when, and whether an answer needed their attention (a safety record, like a safety flag's).
//  - the session recordings they were in (SCRUM-493) -- withdrawn when the account was closed; again here, in case.
// What stays: the account row itself (soft-deleted), so what the person took part in still holds
// together -- their messages stay in other people's conversations as "Deleted user", and payment,
// complaint, suspension and audit records keep pointing at it. Guardianship and organisation
// membership rows hold only ids.
class AnonymiseClosedAccountAction extends Action
{
    private const DOB_REQUEST_KEYS = ['attestedDob', 'newDob', 'priorDob'];

    public const CLOSED_ACCOUNT_NAME = 'a closed account';

    // The notices that carry a WardRef, and the keys in them that hold the person's name.
    private const NOTICES_NAMING_A_PERSON = [
        ClientAccessPausedNotification::class,
        ClientAccessResumedNotification::class,
        TherapyContinuationNotification::class,
        GroupTherapyMemberLeftNotification::class,
        // SCRUM-32 (TT-4.3c): a guardian's "please check in with" notice.
        GuardianSafetyNoticeNotification::class,
        // SCRUM-396: a counsellor named to their clients, and the reason someone gave for declining a time.
        CounsellorUnavailableNotification::class,
        HelpTherapyInviteNotification::class,
        SessionScheduleProposalRejectedNotification::class,
    ];

    // One reference per notice, so every key here belongs to the one person it names. A notice that names a
    // second person must not reuse these keys without a reference of its own (security review, SCRUM-396).
    private const NAME_KEYS = ['clientName', 'memberName', 'wardName', 'counsellorName'];

    // SCRUM-396: free text the person wrote, cleared rather than renamed.
    private const TEXT_KEYS = ['reason'];

    // Returns false when a stored file couldn't be deleted: nothing is marked, and the next run
    // retries.
    public function execute(User $user): bool
    {
        $counsellor = Counsellor::withTrashed()->where('user_id', $user->id)->first();
        $dobRequests = $this->dobRequests($user);

        $owners = [[$user, 'avatarFile'], ...$dobRequests->map(fn (Request $request) => [$request, 'files'])->all()];
        if ($counsellor) {
            array_push($owners, [$counsellor, 'avatarFile'], [$counsellor, 'coverFile']);
        }

        foreach ($owners as [$owner, $relation]) {
            DeleteAttachedFilesAction::new()->execute($owner, 'closed account anonymised', $relation);
        }

        if (collect($owners)->contains(fn (array $owner) => $owner[0]->{$owner[1]}()->exists())) {
            return false;
        }

        // SCRUM-493 (TT-3.4f): the session recordings they were in -- already withdrawn when the account was closed
        // (User::deleting); again here, for an account closed before that existed.
        EraseUserSessionRecordingsAction::new()->execute($user);

        DB::transaction(function () use ($user, $counsellor, $dobRequests) {
            $dobRequests->each(function (Request $request) {
                $request->data = collect($request->data ?? [])->except(self::DOB_REQUEST_KEYS)->all();

                if ($request->status === RequestStatusEnum::pending->value) {
                    $request->status = RequestStatusEnum::inconsequencial->value;
                    $request->responded_at = now();
                }

                $request->saveQuietly();
            });

            $counsellor?->forceFill(['name' => null, 'email' => null, 'phone' => null, 'about' => null])->saveQuietly();

            // SCRUM-381: their safeguarding exceptions stay (the audit trail), without the
            // administrators' and counsellors' free-text reasons about them.
            SafeguardingException::query()->where('ward_id', $user->id)->update(['reason' => null, 'end_reason' => null]);
            Request::query()
                ->safeguardingException($user)
                ->lockForUpdate()
                ->get()
                ->each(function (Request $request) {
                    $request->data = collect($request->data ?? [])->except('reason')->all();

                    // saveQuietly() skips the model hook that would stamp responded_at.
                    if ($request->status === RequestStatusEnum::pending->value) {
                        $request->status = RequestStatusEnum::inconsequencial->value;
                        $request->responded_at = now();
                    }

                    $request->saveQuietly();
                });

            HelpRequest::query()->where('user_id', $user->id)->update(['note' => null, 'closed_note' => null]);
            // SCRUM-32 (TT-4.3c): the free text in safety flags about them -- the counsellor's reason, the
            // notes, the administrators' reasons and outcome note. The flags and their history stay.
            $flagIds = SafetyFlag::query()->where('client_user_id', $user->id)->pluck('id');
            SafetyFlag::query()->whereIn('id', $flagIds)->update(array_fill_keys(SafetyFlag::FREE_TEXT, null));
            SafetyFlagNote::query()->whereIn('safety_flag_id', $flagIds)->whereNotNull('content')->update(['content' => null]);
            // And any notice still waiting (to them, or naming them to their guardians) is cancelled (reviews).
            foreach ($flagIds as $flagId) {
                $cancelled = 0;
                foreach (['client_notice_state', 'guardian_notice_state'] as $column) {
                    $cancelled += SafetyFlag::query()->whereKey($flagId)->whereIn($column, SafetyFlagNoticeStateEnum::unsettledValues())
                        ->update([$column => SafetyFlagNoticeStateEnum::cancelled->value]);
                }
                if ($cancelled) {
                    SafetyFlagEvent::query()->create(['safety_flag_id' => $flagId, 'action' => SafetyFlagEvent::NOTICES_CANCELLED]);
                }
            }
            // SCRUM-399: their devices for web push.
            PushSubscription::query()->where('user_id', $user->id)->delete();
            // SCRUM-624: when they last asked their guardians to pay for a place.
            GuardianPaymentAsk::query()->where('ward_id', $user->id)->delete();
            // SCRUM-424: scheduled or past two-factor resets (who asked, the reason) go with the account.
            TwoFactorReset::query()->where('user_id', $user->id)->delete();
            // SCRUM-396: the reason they gave for declining someone's proposed session time, on the request.
            Request::query()->where('type', RequestTypeEnum::sessionScheduleProposal->value)
                ->where(fn ($query) => $query->where(fn ($query) => $query->where('to_type', $user->getMorphClass())->where('to_id', $user->id))
                    ->when($counsellor, fn ($query) => $query->orWhere(fn ($query) => $query->where('to_type', $counsellor->getMorphClass())->where('to_id', $counsellor->id))))
                ->lockForUpdate()
                ->get()
                ->filter(fn (Request $request) => filled($request->data['reason'] ?? null))
                ->each(function (Request $request) {
                    $request->data = collect($request->data)->except('reason')->all();
                    $request->saveQuietly();
                });
            // SCRUM-513: the free-text reason a rejected request kept (a therapy request, an organisation invitation or
            // application) -- whichever side they were on (as themselves or as their counsellor profile), or when it was
            // about a therapy of theirs. A refund's rejection and approval reasons stay: they belong to the financial
            // record (RespondToRefundRequestAction), and refunds aren't in REJECTION_REASON_TYPES.
            $party = fn ($query, string $side) => $query->where(fn ($query) => $query->where("{$side}_type", $user->getMorphClass())->where("{$side}_id", $user->id))
                ->when($counsellor, fn ($query) => $query->orWhere(fn ($query) => $query->where("{$side}_type", $counsellor->getMorphClass())->where("{$side}_id", $counsellor->id)));
            Request::query()->whereIn('type', Request::REJECTION_REASON_TYPES)
                ->where(fn ($query) => $query->where(fn ($query) => $party($query, 'from'))
                    ->orWhere(fn ($query) => $party($query, 'to'))
                    ->orWhere(fn ($query) => $query->where('for_type', (new Therapy)->getMorphClass())
                        ->whereIn('for_id', Therapy::query()->where('addedby_type', $user->getMorphClass())->where('addedby_id', $user->id)->select('id'))))
                ->lockForUpdate()
                ->get()
                ->filter(fn (Request $request) => filled($request->data['rejectionReason'] ?? null))
                ->each(function (Request $request) {
                    $request->data = collect($request->data)->except('rejectionReason')->all();
                    $request->saveQuietly();
                });
            DB::table('notifications')->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)->delete();
            // SCRUM-39 (security review): and their counsellor profile's, which can name clients.
            if ($counsellor) {
                DB::table('notifications')->where('notifiable_type', $counsellor->getMorphClass())->where('notifiable_id', $counsellor->id)->delete();
            }
            $this->renameInOthersNotices($user);
            if ($user->email) {
                DB::table('password_reset_tokens')->where('email', $user->email)->delete();
                // SCRUM-574: and an administrator's invite to it, never used.
                DB::table('account_invite_tokens')->where('email', $user->email)->delete();
            }
            $user->tokens()->delete();
            $user->journalEntries()->delete();
            // SCRUM-472: already done when the account was closed (User::booted); again here, for accounts closed before.
            RevokeStarsGivenByUserAction::new()->onAccountClosed($user);
            OutcomeCheckIn::query()->where('client_user_id', $user->id)->update(['answers' => null, 'total_score' => null, 'band' => null]);
            // SCRUM-584 (SCRUM-560 M6): the support messages they sent -- as themselves or (older ones) as their counsellor
            // profile -- go for good, with their history and the replies to them. Blanking the name and email (as before)
            // left their words, and the replies, behind.
            $contactIds = Contact::query()->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('addedby_type', $user->getMorphClass())->where('addedby_id', $user->id))
                ->when($counsellor, fn ($query) => $query->orWhere(fn ($query) => $query->where('addedby_type', $counsellor->getMorphClass())->where('addedby_id', $counsellor->id))))
                ->pluck('id')
                // Security review: and the ones they sent as a guest from the same address -- only once that address was
                // proven theirs (verified), so registering someone else's address can't erase that person's messages.
                ->merge($user->email && $user->email_verified_at
                    ? Contact::query()->whereNull('addedby_type')->whereNotNull('email')
                        ->whereRaw('LOWER(TRIM(email)) = ?', [Str::lower(trim($user->email))])->pluck('id')
                    : [])
                ->unique()->values();
            if ($contactIds->isNotEmpty()) {
                ContactEvent::query()->whereIn('contact_id', $contactIds)->delete();
                Contact::query()->whereKey($contactIds)->delete();
                // An open one leaves the inbox's count.
                GetAdminToDoCountsAction::forgetAfterCommit(['user' => $user->id]);
            }
            // SCRUM-558 (M5): a concern they raised about a session's end -- their words and their name on it; the review
            // (and an administrator's decision) stays with the session.
            SessionEndReview::query()->where('raised_by_type', $user->getMorphClass())->where('raised_by_id', $user->id)
                ->update(['note' => null, 'raised_by_type' => null, 'raised_by_id' => null]);
            DB::table('visitors')->where('user_id', $user->id)->update(['user_id' => null]);

            $user->forceFill([
                ...array_fill_keys(User::ANONYMISED_ATTRIBUTES, null),
                'password' => Str::random(64),
                'anonymised_at' => now(),
            ])->saveQuietly();

            // saveQuietly() above skipped the Request saved hook; dob changes and safeguarding
            // requests are admin queue types (SCRUM-388).
            Request::adminQueueChanged(['user' => $user->id]);
        });

        return true;
    }

    // SCRUM-384/73: other people's stored notices that name them -- their counsellors' pause, resume
    // and continuation notices, and "a member left your group" -- found by WardRef (never their id,
    // and under each previous app key too), have the name replaced. SCRUM-386: found through the
    // indexed ward_ref column (generated from data's WardRef), then updated by key -- a plain read,
    // so nothing beyond those rows is locked inside this transaction. A row whose data can't be read
    // has no ward_ref, and is skipped, never the whole anonymisation.
    private function renameInOthersNotices(User $user): void
    {
        $refs = WardRef::allOf($user);

        DB::table('notifications')
            ->whereIn('ward_ref', $refs)
            ->whereIn('type', self::NOTICES_NAMING_A_PERSON)
            ->select(['id', 'data'])
            ->orderBy('id')
            ->each(function (object $row) use ($refs) {
                $data = json_decode((string) $row->data, true);

                if (! is_array($data) || ! in_array($data[WardRef::KEY] ?? null, $refs, true)) {
                    return;
                }

                DB::table('notifications')->where('id', $row->id)->update(['data' => json_encode(self::withoutPerson($data))]);
            });
    }

    // A stored notice's data with the person it names taken out: their name replaced, their own words cleared.
    // Also used by the SCRUM-396 backfill for people already anonymised.
    public static function withoutPerson(array $data): array
    {
        foreach (self::NAME_KEYS as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = self::CLOSED_ACCOUNT_NAME;
            }
        }
        foreach (self::TEXT_KEYS as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = null;
            }
        }

        return $data;
    }

    private function dobRequests(User $user)
    {
        return Request::query()
            ->whereIn('type', [RequestTypeEnum::ageVerification->value, RequestTypeEnum::dobChange->value])
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('from_type', $user->getMorphClass())->where('from_id', $user->id))
                ->orWhere(fn ($q) => $q->where('for_type', $user->getMorphClass())->where('for_id', $user->id)))
            ->get();
    }
}

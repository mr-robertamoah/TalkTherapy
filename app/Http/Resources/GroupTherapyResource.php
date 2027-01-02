<?php

namespace App\Http\Resources;

use App\Actions\GroupTherapy\DecideGroupSponsoredMembersAction;
use App\Actions\GroupTherapy\GetGroupSessionPaymentRosterAction;
use App\Actions\GroupTherapy\GetGroupTherapyPaymentRosterAction;
use App\Actions\GroupTherapy\GetOrganizationsPayingForGroupPlaceAction;
use App\Actions\SafeguardingException\GetPausedGroupMembersAction;
use App\Actions\Safety\EnsureCanFlagClientAction;
use App\Actions\Session\GetGatedSessionIdsForViewerAction;
use App\Actions\User\ConfirmItsYouAction;
use App\Actions\Video\EnsureVideoIsAvailableForSessionAction;
use App\Actions\VideoConsent\HasValidVideoConsentForSessionAction;
use App\Enums\ConstantsEnum;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\SafeguardingException;
use App\Support\AdminAuthority;
use App\Support\SimulatedPayments;
use App\Support\TherapyPrice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GroupTherapyResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $activeSession = null;
        $activeDiscussion = null;
        $user = $request->user();

        if ($user && $this->isParticipant($user)) {
            $activeSession = $this->getActiveSession($user);
        }

        if ($user?->counsellor) {
            $activeDiscussion = $this->getActiveDiscussion($user->counsellor);
        }

        $isAnonymous = $this->addedByUserIsMaskedFor($user);

        // TT-7.4d-a/SCRUM-258: `paymentStatus` below is "the group's latest transaction by ANY
        // member" -- correct for TT-7.4c's existing counsellor-facing indicator (which cares
        // whether the group has at least one paid transaction on record), but meaningless as an
        // answer to "have I, the viewer, paid my own share" once more than one member can have
        // their own Transaction row. Scoped to the viewer specifically, via the same
        // latestTransactionFor() method SessionResource now also uses -- only queried for a PAID,
        // PER_THERAPY group (reviewer finding: mirrors TherapyResource's own identical guard) --
        // a PER_SESSION group's transactions live on its Sessions, not here, so this query would
        // just return empty for one; guarding it out entirely avoids the wasted round-trip, same
        // as the FREE-case guard already does.
        $isPaidPerTherapyGroup = $this->payment_type === TherapyPaymentTypeEnum::paid->value
            && ($this->payment_data['per'] ?? null) === TherapyPerPaymentEnum::therapy->value;

        $viewerTransaction = $isPaidPerTherapyGroup && $user
            ? $this->latestTransactionFor($user)
            : null;

        // TT-7.4d-d/SCRUM-261: the counsellor-facing per-member payment roster -- a deliberate,
        // scoped exception to this codebase's otherwise-universal anonymity rule
        // (TherapyTrait::addedByUserIsMaskedFor(), RequestResource, MessageResource all mask
        // identity from the counsellor too). Only THIS group's own counsellor (not any counsellor
        // anywhere) ever receives it, and only real identity for payment reconciliation -- nothing
        // else about an anonymous group becomes de-anonymized. PER_SESSION excluded, same reasoning
        // as $viewerTransaction above: a PER_SESSION group's payment status lives per-session, not
        // per-group, so a single flat per-member roster row can't represent it correctly.
        $isRosterEligibleCounsellor = $isPaidPerTherapyGroup
            && $user?->counsellor
            && $this->isCounsellor($user->counsellor);

        // SCRUM-595: the viewer as a paying member (never a counsellor of it) -- whose organisation may pay for their place,
        // per use. SCRUM-616: a retainer never covers a group place, so this is the only way an organisation pays for one.
        $sponsoredMembers = $this->resource->sponsoredMembersState();
        $isPayingMember = $sponsoredMembers !== null && $user && $this->isParticipant($user) && ! $this->isCounsellorUser($user);
        $payersFor = GetOrganizationsPayingForGroupPlaceAction::new();
        // SCRUM-616: paid per session -- the offer for each session type, at that type's price; the online answer is also
        // the group's own (a group's price is its online price), so it isn't worked out twice.
        $isPaidPerSession = $this->payment_type === TherapyPaymentTypeEnum::paid->value
            && ($this->payment_data['per'] ?? null) === TherapyPerPaymentEnum::session->value;
        $sessionCover = $isPayingMember && $isPaidPerSession ? $payersFor->bySessionType($this->resource, $user) : null;
        $payers = match (true) {
            ! $isPayingMember => collect(),
            $sessionCover !== null => $sessionCover[SessionTypeEnum::online->value]['payers'],
            default => $payersFor->execute($this->resource, $user),
        };
        // Told why no organisation pays for the place when one otherwise would (the member created the group, or the cap).
        $coverRefusal = match (true) {
            ! $isPayingMember || $payers->isNotEmpty() => null,
            $sessionCover !== null => $sessionCover[SessionTypeEnum::online->value]['refusal'],
            default => $payersFor->refusalToTell($this->resource, $user),
        };

        // SCRUM-381/384: what this group's active counsellors see about paused members (one query).
        $seesPausedMembers = $user && $this->status !== TherapyStatusEnum::ended->value && $this->isCounsellorUser($user);

        return [
            'id' => $this->id,
            'name' => $this->name,
            // Recognizes pivot-attached members too (SCRUM-69/SCRUM-72), not just the creator
            // or an assigned counsellor -- lets the frontend hide the "join" action for an
            // already-joined member.
            'isParticipant' => $user ? $this->isParticipant($user) : false,
            // SCRUM-73: an ordinary member (not the creator, not a counsellor) -- who may leave.
            'isMember' => $user && ! $this->isUser($user) && ! $this->isCounsellorUser($user) && $this->membershipOf($user) !== null,
            // Current members only (a member who left frees their place). From the loaded list when a
            // caller eager-loaded it (as the masking rule does), not one more query.
            'membersCount' => $this->relationLoaded('users') ? $this->users->count() : $this->users()->count(),
            'addedby' => match (true) {
                $this->addedby_type == Counsellor::class => new CounsellorMiniResource($this->addedby),
                // SCRUM-345: never the real id -- it would let viewers link the anonymous creator
                // across groups and requests. Nothing in the frontend needs it for a masked creator.
                $isAnonymous => ['id' => null, 'fullName' => ConstantsEnum::anonymousUserLabel->value],
                // SCRUM-602: an outsider reading it sees its creator (a client) as "Member".
                $this->showsPeopleAsMembersTo($user) => $this->resource::memberView(),
                default => new UserMiniResource($this->addedby),
            },
            'public' => (bool) $this->public,
            // SCRUM-354: likes and comments exist only on public therapies -- a count and the viewer's
            // own like, never who liked it.
            'engagement' => $this->when($this->acceptsPublicEngagement(), fn () => [
                'likesCount' => $this->likes()->count(),
                'isLiked' => (bool) $user && $this->likes()->where('user_id', $user->id)->exists(),
                'commentsCount' => $this->comments()->count(),
            ]),
            'anonymous' => (bool) $this->anonymous,
            'allowInPerson' => (bool) $this->allow_in_person,
            'allowAnyone' => (bool) $this->allow_anyone,
            'counsellors' => CounsellorMiniResource::collection($this->counsellors),
            // SCRUM-347: `counsellors` includes invited/left ones; the report form offers only these.
            'activeCounsellorIds' => $this->counsellors
                ->filter(fn ($counsellor) => $counsellor->pivot?->state === CounsellorGroupTherapyStateEnum::active->value)
                ->pluck('id')->values(),
            'about' => $this->about,
            'sessionsHeld' => $this->sessionsHeld,
            // SCRUM-592: the price can no longer change (someone has paid, or a session was held) -- the edit form hides it.
            // Only for those who may change the price (review: to anyone else it would say someone has paid).
            'priceLocked' => $this->when(TherapyPrice::mayEdit($request->user(), $this->resource), fn () => TherapyPrice::isLocked($this->resource)),
            'status' => $this->status,
            'statusLabel' => $this->getStatusLabel(),
            'paymentData' => $this->payment_data,
            // SCRUM-263: null for anyone but this group's counsellors and administrators.
            'paymentStatus' => $this->showsPaymentStatusTo($user) ? $this->latestTransaction?->status : null,
            // TT-7.4d-a/SCRUM-258: viewer-scoped counterparts to the model-wide `paymentStatus`
            // above, additive so TT-7.4c's existing counsellor consumer of `paymentStatus` is
            // unaffected -- mirrors TherapyResource/SessionResource's own `transactionId`/
            // `refundRequestStatus` naming exactly. `viewerPaymentStatus` is the one genuinely new
            // concept: TherapyResource never needed it, since an individual Therapy's single-payer
            // model means its own `paymentStatus` already IS the viewer's own status.
            'viewerPaymentStatus' => $viewerTransaction?->status,
            // TT-7.4d-c/SCRUM-260: viewer-scoped counterpart to TherapyResource's own unscoped
            // `refundStatus` -- safe unscoped there (one payer), but this resource is multi-payer,
            // so it's derived from the same $viewerTransaction as viewerPaymentStatus/transactionId
            // above rather than the group-wide `latestTransaction`. Needed once TT-7.4d-c enables
            // real refund requests for group members: without it, a member whose refund succeeds
            // would keep seeing "Paid" forever (paymentStatus/viewerPaymentStatus never flip off
            // SUCCESS on refund -- see TT-7.7a's decision-log entry).
            'refundStatus' => $viewerTransaction?->successfulRefund?->status,
            'transactionId' => $viewerTransaction?->id,
            'refundRequestStatus' => $viewerTransaction?->latestRefundRequest?->status,
            // SCRUM-620 (SCRUM-593): whether the viewer paid their own payment for it themselves -- false when a guardian
            // paid for their place (only the payer may ask for its refund: RequestRefundAction).
            'viewerIsPayer' => (bool) $viewerTransaction?->isPaidBy($user),
            // SCRUM-568 (SCRUM-561 M6): whether the viewer's own payment, and the refund refundStatus reports, were
            // simulated -- from those records, never from the switch (paymentsSimulated is true for every paid one while
            // it is on, a real payment made before included). Drive the refund labels.
            'paymentIsSimulated' => (bool) $viewerTransaction?->is_simulated,
            'refundIsSimulated' => (bool) $viewerTransaction?->successfulRefund?->is_simulated,
            // SCRUM-599: the per-session twin -- fetched on its own, paged (api.group.therapies.session_payments, which
            // checks the same thing again).
            'seesSessionPaymentRoster' => GetGroupSessionPaymentRosterAction::shownTo($this->resource, $user),
            // TT-7.4d-d/SCRUM-261
            'paymentRoster' => $this->when(
                $isRosterEligibleCounsellor,
                fn () => GetGroupTherapyPaymentRosterAction::new()->execute($this->resource)
            ),
            'sessionsCreated' => $this->sessionsCreated,
            'paymentType' => $this->payment_type,
            // SCRUM-564 (SCRUM-561): a paid one whose payments are simulated -- the switch is on, or it started while it
            // was (SimulatedPayments::appliesTo()). The price shows "free during testing" and paying reads "Continue".
            'paymentsSimulated' => $this->payment_type === TherapyPaymentTypeEnum::paid->value && SimulatedPayments::appliesTo($this->resource),
            'sessionType' => $this->session_type,
            'paidSessions' => $this->paidSessions,
            'freeSessions' => $this->freeSessions,
            'cases' => TherapyCaseResource::collection($this->cases),
            'maxSessions' => $this->max_sessions,
            'maxUsers' => $this->max_users,
            'maxCounsellors' => $this->max_counsellors,
            // SCRUM-389: on the group's page -- whether it can take another counsellor (its creator's
            // "find a counsellor") and the viewer's own button (an offer, or one waiting).
            'canTakeCounsellor' => $this->resource->canTakeCounsellor(),
            ...($this->resource->viewerCard ? ['viewer' => $this->resource->viewerCard] : []),
            // SCRUM-180: only for its client, and only when an organisation pays (ResolveTherapySponsorAction) --
            // for anyone else the key isn't there.
            ...($this->resource->viewerSponsor ? ['sponsor' => $this->resource->viewerSponsor] : []),
            // SCRUM-595: whether it accepts members whose organisation pays for their place (ACCEPTED, NOT_ACCEPTED or
            // UNDECIDED) -- for a paid group while organisations are on, else null. Shown to everyone who sees the group's
            // payment details, counsellors deciding whether to join included.
            'sponsoredMembers' => $sponsoredMembers,
            // The one-off choice is still to make (a group from before it existed): its creator, or -- once the creator's account is gone -- an overseeing administrator (decision D).
            'canDecideSponsoredMembers' => $sponsoredMembers === 'UNDECIDED' && $user && $this->status !== TherapyStatusEnum::ended->value
                && ($this->isCreatedBy($user) || DecideGroupSponsoredMembersAction::decidesAsAdministrator($this->resource, $user)),
            'decidesSponsoredMembersAsAdministrator' => $sponsoredMembers === 'UNDECIDED' && $user && DecideGroupSponsoredMembersAction::decidesAsAdministrator($this->resource, $user),
            // SCRUM-595: the organisations that would pay for the member's place per use ("Paid by your organisation") --
            // only their own. (SCRUM-616: there is no orgRetainerCoverage for a group -- a retainer covers none.)
            'organizationPayers' => $payers->values(),
            // SCRUM-595: why the member's organisation doesn't pay for their place here, when it otherwise would (own_group,
            // no_cap, over_cap -- GroupPlaceCover::TOLD), or null.
            'organizationCoverRefusal' => $coverRefusal,
            // SCRUM-616: paid per session -- the same two, for a session of each type (ONLINE, IN_PERSON), at its price; the
            // session's pay controls pick by the session's type (Support/organisationPays.js sessionOrganisationCover).
            'sessionOrganizationCover' => $sessionCover,
            // SCRUM-594/595: a paid group's place can't be paid for until a counsellor would share the payment.
            'paymentWaitsForCounsellor' => $this->payment_type === TherapyPaymentTypeEnum::paid->value && $this->resource->payableCounsellorsFor()->isEmpty(),
            'topicsCount' => $this->topicsCount,
            'createdAt' => $this->created_at,
            // SCRUM-601 (review L1): shown masked like a list's when the strict payment gate keeps it from this viewer.
            'activeSession' => $activeSession ? new SessionResource(GetGatedSessionIdsForViewerAction::new()->mark($this->resource, $user, collect([$activeSession]))->first()) : null,
            'activeDiscussion' => $activeDiscussion ? new DiscussionResource($activeDiscussion) : null,
            // SCRUM-288: the viewer's own state only -- never another member's.
            'viewerAccessPaused' => $this->pauseStateFor($user, counterparty: false)['viewer'],
            // SCRUM-587: whether the viewer acts as an administrator here (AdminAuthority::over) -- the page offers admin actions
            // by this, never by the account's own isAdmin, so an administrator who is a client here sees a client's page.
            'viewerActsAsAdmin' => $user ? AdminAuthority::over($user, $this->resource) : false,
            // The user's decision (2026-11-05): a minor needs a guardian's video consent for group
            // video. SCRUM-313: true while they have none for the live session (the whole group's or
            // that session's), so the page offers "ask a parent or guardian" instead of "join video"
            // (EnsureVideoIsAvailableForSessionAction re-checks every join). Only about the viewer,
            // never another member.
            'viewerNeedsGuardianVideoConsent' => $user && $this->isParticipant($user)
                && EnsureVideoIsAvailableForSessionAction::new()->groupVideoNeedsGuardianConsent($this->resource, $user)
                && ! ($activeSession && HasValidVideoConsentForSessionAction::new()->forGroupMember($activeSession, $user)),
            // SCRUM-381 (changing SCRUM-288): only for this group's active counsellors -- the members
            // paused for a missing guardian, named as the group shows them (an anonymous member stays
            // "Anonymous") and keyed by something other than their user id. The group carries on.
            'pausedMembers' => $this->when(
                $seesPausedMembers,
                fn () => GetPausedGroupMembersAction::new()->execute($this->resource)
                    ->map(fn (array $member) => ['key' => $member['key'], 'name' => $member['name'], 'exceptionRequested' => $member['exceptionRequested']])
                    ->values(),
            ),
            // SCRUM-384: the request form's limit (SafeguardingExceptionRequestModal), for the same
            // counsellors, from the model rather than a copy in the UI.
            'safeguardingExceptionMaxDays' => $this->when($seesPausedMembers, SafeguardingException::MAX_DAYS),
            // SCRUM-438: only for its counsellor -- what exporting their notes as a PDF asks for
            // (never while their counsellor role is suspended).
            'notesExport' => $this->when(
                $user && $this->isCounsellorUser($user) && ! $user->isSuspendedAsCounsellor(),
                fn () => [...ConfirmItsYouAction::new()->requirements($user), 'maxNotes' => (int) config('limits.notes_export_max_notes')],
            ),
            // SCRUM-32: only for its counsellors, while the feature is on -- whether they can raise a safety
            // flag for a member now.
            'canRaiseSafetyFlag' => $this->when(
                config('safety.enabled') && $user && $this->isCounsellorUser($user),
                fn () => EnsureCanFlagClientAction::new()->canFlag(fn (EnsureCanFlagClientAction $can) => $can->forGroupCounsellor($user, $this->resource)),
            ),
        ];
    }
}

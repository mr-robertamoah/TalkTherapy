<?php

namespace App\Http\Resources;

use App\Actions\Organization\GetRetainerCoveringOrganizationAction;
use App\Actions\OutcomeCheckIn\CheckInAccess;
use App\Actions\Safety\EnsureCanFlagClientAction;
use App\Actions\Session\GetGatedSessionIdsForViewerAction;
use App\Actions\Therapy\DeclineTherapyOrganizationCoverAction;
use App\Actions\Therapy\ResolveTherapySponsorAction;
use App\Actions\User\ConfirmItsYouAction;
use App\Actions\VideoConsent\GetCurrentValidVideoConsentForTherapyAction;
use App\Actions\VideoConsent\GetWardForVideoConsentableAction;
use App\Enums\ConstantsEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Models\SafeguardingException;
use App\Models\User;
use App\Support\AdminAuthority;
use App\Support\OrganizationsFeature;
use App\Support\SimulatedPayments;
use App\Support\TherapyPrice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TherapyResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // TODO load up active session and discussion
        $activeSession = null;
        $activeDiscussion = null;
        $user = $request->user();
        $counsellor = $this->counsellor()->withTrashed()->first();
        $pause = $this->pauseStateFor($user);

        if ($user && $this->isParticipant($user)) {
            $activeSession = $this->getActiveSession($user);
        }

        if ($user?->counsellor) {
            $activeDiscussion = $this->getActiveDiscussion($user->counsellor);
        }

        // TT-7.7b/SCRUM-250 (security-engineer finding, HIGH -- SessionResource's own identical
        // fix): `latestTransaction` is "latest across ALL eligible payers", not scoped to the
        // current viewer. Scoped here to the viewer's own transaction so a co-participant (or the
        // assigned counsellor, never the payer) can never see another client's transactionId or
        // refund/dispute status. Only queried for a PAID, PER_THERAPY engagement -- guarded BEFORE
        // running the query, mirroring orgRetainerCoverage()'s own early-return.
        $viewerTransaction = $user && $this->payment_type === TherapyPaymentTypeEnum::paid->value && ($this->payment_data['per'] ?? null) === 'PER_THERAPY'
            ? $this->transactions()->where('user_id', $user->id)->latest('created_at')->first()
            : null;

        $showsPaymentStatus = $this->showsPaymentStatusTo($user);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'user' => match (true) {
                // SCRUM-345/348: never the real id -- a stable id would let a viewer (the counsellor
                // included) link the same anonymous client across therapies. The server picks the
                // recipient of a therapy message itself (ResolveTherapyMessageRecipientAction).
                $this->addedByUserIsMaskedFor($user) => ['id' => null, 'fullName' => ConstantsEnum::anonymousUserLabel->value],
                // SCRUM-602: an outsider reading it sees its client as "Member".
                $this->addedby_type === User::class && $this->showsPeopleAsMembersTo($user) => $this->resource::memberView(),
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
            'counsellor' => $this->when($counsellor, new CounsellorMiniResource($counsellor)),
            'backgroundStory' => $this->background_story,
            'sessionsHeld' => $this->sessionsHeld,
            // SCRUM-592: the price can no longer change (someone has paid, or a session was held) -- the edit form hides it.
            // Only for those who may change the price (review: to anyone else it would say someone has paid).
            'priceLocked' => $this->when(TherapyPrice::mayEdit($request->user(), $this->resource), fn () => TherapyPrice::isLocked($this->resource)),
            'status' => $this->status,
            'statusLabel' => $this->getStatusLabel(),
            'paymentData' => $this->payment_data,
            // SCRUM-368: the client's own payment -- only for the client, the counsellor and
            // administrators, never for someone browsing a public therapy.
            'paymentStatus' => $showsPaymentStatus ? $this->latestTransaction?->status : null,
            // TT-7.7e/SCRUM-253: unlike refundRequestStatus below (deliberately viewer-scoped --
            // it discloses a specific client's own pending/rejected ask), "has this transaction
            // actually been refunded" is a coarse, non-identifying fact about the same
            // latestTransaction paymentStatus already exposes above -- so it's
            // exposed the same way (to the same viewers since SCRUM-368). Safe specifically BECAUSE an individual Therapy has
            // exactly one payer -- GroupTherapy (multiple payers) uses its own separate
            // GroupTherapyResource, not this one, and deliberately does NOT get this field (see
            // SessionResource's identical field for why its own shared, multi-payer-capable
            // version of this exact field needs the opposite treatment). Once set, the
            // client/counsellor UI shows "Refunded" instead of a now-stale "Paid" (paymentStatus
            // itself never changes on refund -- see
            // TT-7.7a's own decision-log entry on why refunds live in their own table).
            'refundStatus' => $showsPaymentStatus ? $this->latestTransaction?->successfulRefund?->status : null,
            // TT-7.7b/SCRUM-250
            'transactionId' => $viewerTransaction?->id,
            'refundRequestStatus' => $viewerTransaction?->latestRefundRequest?->status,
            // SCRUM-620 (SCRUM-593): whether the viewer paid their own payment for it themselves -- false when a guardian
            // paid for their place (only the payer may ask for its refund: RequestRefundAction).
            'viewerIsPayer' => (bool) $viewerTransaction?->isPaidBy($user),
            // SCRUM-568 (SCRUM-561 M6): whether the viewer's own payment, and the refund refundStatus reports, were
            // simulated -- from those records, never from the switch (paymentsSimulated is true for every paid one while
            // it is on, a real payment made before included). Drive the refund labels.
            'paymentIsSimulated' => (bool) $viewerTransaction?->is_simulated,
            'refundIsSimulated' => $showsPaymentStatus && (bool) $this->latestTransaction?->successfulRefund?->is_simulated,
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
            'topicsCount' => $this->topicsCount,
            'createdAt' => $this->created_at,
            // SCRUM-601 (review L1): shown masked like a list's when the strict payment gate keeps it from this viewer.
            'activeSession' => $activeSession ? new SessionResource(GetGatedSessionIdsForViewerAction::new()->mark($this->resource, $user, collect([$activeSession]))->first()) : null,
            'activeDiscussion' => $activeDiscussion ? new DiscussionResource($activeDiscussion) : null,
            'orgRetainerCoverage' => $retainerCoverage = $this->orgRetainerCoverage($user),
            // SCRUM-616: only for its client -- "I'll pay for this therapy myself" (null when there's nothing to show).
            'orgCoverOptOut' => $this->orgCoverOptOut($user, $retainerCoverage !== null),
            // SCRUM-180: the "Sponsored" badge -- only for its client (the key isn't there for anyone else).
            ...(($sponsor = ResolveTherapySponsorAction::new()->forOne($this->resource, $user)) ? ['sponsor' => $sponsor] : []),
            'videoConsent' => $this->videoConsentData($user),
            // SCRUM-288: the viewer's own state -- paused for a missing guardian (memoised on the
            // request's user, so one query at most for a minor and none for an adult). SCRUM-382: the
            // gate's own rule (pauseStateFor()), so someone acting as its counsellor is never paused here.
            'viewerAccessPaused' => $pause['viewer'],
            // SCRUM-587: whether the viewer acts as an administrator here (AdminAuthority::over) -- the page offers admin actions
            // by this, never by the account's own isAdmin, so an administrator who is a client here sees a client's page.
            'viewerActsAsAdmin' => $user ? AdminAuthority::over($user, $this->resource) : false,
            // Only for this therapy's own counsellor: their client's state (it makes them read-only too).
            'clientAccessPaused' => $this->when(! is_null($pause['client']), $pause['client']),
            // SCRUM-381: only for that counsellor, while their client is paused -- whether a request
            // for a safeguarding exception is already waiting for the super administrator.
            'safeguardingExceptionRequested' => $this->when($pause['client'] === true, fn () => $this->requests()->pendingSafeguardingException()->exists()),
            // SCRUM-438: only for its counsellor -- what exporting their notes as a PDF asks for
            // (never while their counsellor role is suspended).
            'notesExport' => $this->when(
                (bool) ($user?->counsellor && ! $this->isHelpChat() && $this->isCounsellor($user->counsellor) && ! $user->isSuspendedAsCounsellor()),
                fn () => [...ConfirmItsYouAction::new()->requirements($user), 'maxNotes' => (int) config('limits.notes_export_max_notes')],
            ),
            // SCRUM-32: only for its counsellor, and only while the feature is on -- whether they can raise a
            // safety flag here now (the client's resource never has the key).
            'canRaiseSafetyFlag' => $this->when(
                config('safety.enabled') && $user?->counsellor && (int) $this->counsellor_id === (int) $user->counsellor->id,
                fn () => EnsureCanFlagClientAction::new()->canFlag(fn (EnsureCanFlagClientAction $can) => $can->forTherapy($user, $this->resource)),
            ),
            // SCRUM-384: the request form's limit, from the model rather than a copy in the UI.
            // SCRUM-37: whether this therapy's check-ins panel shows -- its counsellor or its client, while the feature is
            // on; the panel fetches the rest.
            'checkInsEnabled' => $this->when(
                (bool) config('check_ins.enabled') && (CheckInAccess::isCounsellor($user, $this->resource) || CheckInAccess::isClient($user, $this->resource)),
                true,
            ),
            'safeguardingExceptionMaxDays' => $this->when($pause['client'] === true, SafeguardingException::MAX_DAYS),
            // SCRUM-500 (TT-4.43b): the client's offer settings -- only for the client, and for an active guardian of a
            // client who is a minor (their switches; review L4). Nobody else learns a private therapy is open to offers
            // here. offersClosedByGuardian (review D6): the guardian's block is on (the minor can't turn them on).
            ...$this->offerSettingsFor($user),
        ];
    }

    private function offerSettingsFor(?User $user): array
    {
        $client = $this->addedby;

        if (! $user || ! $client instanceof User) {
            return [];
        }

        $isClient = $client->is($user);
        $isGuardian = ! $isClient && ! $this->isHelpChat() && ! $client->isAdult() && $user->isActiveGuardianOf($client);

        if (! $isClient && ! $isGuardian) {
            return [];
        }

        return [
            'openToOffers' => (bool) $this->open_to_offers,
            'offersShowStory' => (bool) $this->offers_show_story,
            'offersClosedByGuardian' => $this->offersBlockedByGuardian(),
            // SCRUM-501: which controls the page shows -- the client's (the edit form) or the guardian's (off, allow again).
            'offersViewer' => $isClient ? 'client' : 'guardian',
        ];
    }

    // TT-3.1e-f/SCRUM-285: null (the whole section doesn't apply) unless this therapy actually
    // has a minor client -- avoids the ward/guardian/consent lookups below on every ordinary
    // (adult-client) therapy page load. `viewerIsGuardian` is display-only, matching
    // computedIsCounsellor's own existing role elsewhere on this page -- the real authorization
    // boundary is always the backend Action itself (GrantVideoConsentAction/
    // RevokeVideoConsentAction/SetVideoConsentModeAction), not this flag.
    //
    // Security-review finding (2026-09-11, HIGH): a `public` Therapy is reachable by ANY
    // visitor, including a guest, before this method ran at all -- EnsureUserHasAccessToTherapyAction
    // explicitly returns for `$therapy->public` before even checking whether $user exists. Unlike
    // this resource's own 'user'/orgRetainerCoverage fields (both gated behind
    // addedByUserIsMaskedFor()), this method had NO gate of its own, so it disclosed that a
    // public therapy's client is a minor, the therapy's consent mode, whether consent is
    // currently valid, and the granting/revoking guardian's real name, to a completely
    // unauthenticated/unrelated visitor. Gated the same way every other guardian-facing surface
    // in this feature already is: the viewer must actually be a participant (client or
    // counsellor) OR a guardian of this specific ward.
    private function videoConsentData(?User $user): ?array
    {
        // Resolved before the participant/guardian gate below (not $this->addedby directly) --
        // GetWardForVideoConsentableAction already safely returns null for a non-User addedby
        // (e.g. an org-owned Therapy), where calling User::isGuardianOf() on a non-User value
        // would otherwise be a type error.
        $wardResolver = GetWardForVideoConsentableAction::new();
        $ward = $wardResolver->execute($this->resource);

        // TT-4.10b/SCRUM-291: "adult client" was a live $ward->isAdult() re-check -- now prefers
        // the therapy's own stable client_was_minor_at_creation snapshot (TT-4.10a) via
        // GetWardForVideoConsentableAction::isMinor(), closing the self-editable-dob bypass
        // SCRUM-287 found.
        if (! $ward || ! $wardResolver->isMinor($this->resource)) {
            return null;
        }

        // SCRUM-609: a guardianship that counts, of a ward who is still a minor (as offerSettingsFor()).
        $isGuardian = (bool) ($user && $user->isActiveGuardianOfMinor($ward));

        if (! $user || ! ($this->isParticipant($user) || $isGuardian)) {
            return null;
        }

        $currentConsent = GetCurrentValidVideoConsentForTherapyAction::new()->execute($this->resource);

        return [
            'mode' => $this->video_consent_mode,
            'viewerIsGuardian' => $isGuardian,
            'current' => $currentConsent ? new VideoConsentResource($currentConsent) : null,
        ];
    }

    // TT-7.3b-k/SCRUM-242: a non-financial disclosure -- that an organisation's retainer covers this therapy,
    // so no payment is asked for (the payment banner, usePayment.js). Only the org's name is exposed, never
    // fee/compensation/payout figures. Applies to Therapy only, not GroupTherapy -- retainer coverage checks
    // a therapy's single counsellor, and GroupTherapy org billing is out of scope here the same way
    // TT-7.5a's strict-gate feature excluded it.
    //
    // SCRUM-180 (the user's decision, 2026-11-12): which organisation is the client's own business -- it may
    // be their employer or school. The name goes to the client, and to anyone only on a public,
    // non-anonymous therapy (whose client everyone can already see). Its counsellor on a private or
    // anonymous one is told it's covered (organizationName null), so their page doesn't show it unpaid;
    // anyone else on an anonymous one, nothing (SCRUM-242 review: naming the organisation would narrow down
    // who the client is).
    // SCRUM-616: for its client only -- declined: they chose to pay for it themselves (their organisation's retainer no
    // longer covers it); canDecline: they may make that choice now (DeclineTherapyOrganizationCoverAction::closedBecause).
    // Null when neither applies, and while organisations are switched off.
    private function orgCoverOptOut(?User $user, bool $covered): ?array
    {
        if (! $user || ! $this->isUser($user) || ! OrganizationsFeature::enabled()) {
            return null;
        }

        if ($this->resource->organizationCoverDeclined()) {
            // declinedAt: sessions that started before it stay covered (the page shows them so, nothing to pay).
            return ['declined' => true, 'canDecline' => false, 'declinedAt' => $this->organization_cover_declined_at->toIso8601String()];
        }

        return $covered && DeclineTherapyOrganizationCoverAction::closedBecause($this->resource, $user, covered: true) === null
            ? ['declined' => false, 'canDecline' => true]
            : null;
    }

    private function orgRetainerCoverage(?User $user): ?array
    {
        if (! $this->addedby instanceof User) {
            return null;
        }

        $isClient = $user && $this->isUser($user);
        // SCRUM-180: on a private one only the client learns which organisation pays. SCRUM-602 (security review): on a
        // public, non-anonymous one, also those who see its client's name -- never an outsider or a guest, to whom the
        // organisation (an employer, a school) could say who the client is.
        $namesIt = $isClient || ($this->public && ! $this->anonymous && ! $this->showsPeopleAsMembersTo($user));
        $isItsCounsellor = $user?->counsellor && (int) $this->counsellor_id === (int) $user->counsellor->id;

        if (! $namesIt && ! $isItsCounsellor) {
            return null;
        }

        // Skip the query entirely for a therapy the frontend could never show a Pay control for
        // in the first place -- avoids a join-heavy lookup on every FREE-therapy page load.
        if ($this->payment_type !== TherapyPaymentTypeEnum::paid->value) {
            return null;
        }

        $organization = GetRetainerCoveringOrganizationAction::new()->execute($this->resource, $this->addedby);

        return $organization ? ['organizationName' => $namesIt ? $organization->name : null] : null;
    }
}

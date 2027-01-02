<?php

namespace App\Http\Resources;

use App\Actions\Session\EnsureConfirmedByAnotherPersonAction;
use App\Actions\SessionAttendance\EnsureCanViewSessionAttendanceAction;
use App\Actions\SessionAttendance\GetSessionAttendanceRegisterAction;
use App\Actions\SessionEnd\EnsureCanDisputeSessionEndAction;
use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Models\Counsellor;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\AdminAuthority;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SessionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isIndividualTherapy = $this->for_type === Therapy::class;
        // TT-7.7b/SCRUM-250 (security-engineer finding, HIGH): `latestTransaction` is "latest
        // across ALL eligible payers, not scoped to the current viewer" (see its own comment on
        // Session/TherapyTrait) -- for a GroupTherapy session with several members, exposing ITS
        // transactionId/refundRequestStatus unconditionally would leak a co-participant's own
        // transaction identity and refund/dispute status to every other member. Scoped here to
        // the transaction actually belonging to the viewer (also correctly resolves to null for
        // the assigned counsellor, who is never the payer).
        //
        // Only queried for a PAID session -- guarded BEFORE running the query, not just before
        // reading its result, so the common FREE case (e.g. the counsellor calendar's own N+1
        // regression test) never pays for it at all.
        //
        // TT-7.4d-a/SCRUM-258: this used to be its own inline query -- promoted to
        // Session::latestTransactionFor(), the same method GroupTherapyResource/TT-7.4d-d's
        // roster now share, instead of three near-identical copies of "this user's own latest
        // transaction for this payable."
        $viewerTransaction = $this->payment_type === 'PAID' && $request->user()
            ? $this->latestTransactionFor($request->user())
            : null;
        // SCRUM-263/368: the session's own payment status (whoever paid) only for those it is about --
        // see Session::showsPaymentStatusTo().
        // Only asked when there is a status to show (most sessions are free, with no transaction).
        $showsPaymentStatus = $this->latestTransaction && $this->showsPaymentStatusTo($request->user());
        $payment = $this->paymentFields($viewerTransaction, $showsPaymentStatus, $isIndividualTherapy, $request->user());

        if ($this->resource->contentGated) {
            return $this->gatedArray($payment);
        }

        $currentTopic = $this->currentTopic;
        // SCRUM-442: the meeting place only for the therapy's or group's own participants and administrators --
        // the session list is readable by guests for a public therapy. Asked only when there is a place.
        $showsLocation = $this->hasLocation() && $this->showsLocationTo($request->user());
        // SCRUM-445: attendance only for an in-person session, and only where the caller loaded it
        // (SessionService::getSession) -- lists and the calendar never pay for it.
        $hasAttendance = $this->type === SessionTypeEnum::in_person->value && $this->relationLoaded('attendances');

        return [
            'id' => $this->id,
            'userId' => $this->addedby_type == Counsellor::class ? $this->addedby->user->id : $this->maskedUserId($this->addedby, $request->user()),
            'updatedById' => $this->updatedby_type == Counsellor::class ? $this->updatedby->user_id : $this->maskedUserId($this->updatedby, $request->user(), (bool) $this->updatedby_anonymous),
            // SCRUM-539: whether this viewer may confirm the start or end waiting on the session -- the server's own rule
            // (EnsureConfirmedByAnotherPersonAction::mayConfirm, the other side of whoever asked), so the page never works
            // out a side of its own. About the viewer only: it names nobody. Null when nothing is waiting to be confirmed
            // (only then is it worked out, so lists pay nothing for other statuses).
            'viewerConfirms' => in_array($this->status, [SessionStatusEnum::in_session_confirmation->value, SessionStatusEnum::held_confirmation->value], true)
                ? EnsureConfirmedByAnotherPersonAction::mayConfirm($this->resource, $request->user())
                : null,
            // SCRUM-587: whether the viewer acts as an administrator on this session's therapy or group (AdminAuthority::over) -- the page offers admin actions
            // by this, never by the account's own isAdmin, so an administrator who is a client here sees a client's page.
            'viewerActsAsAdmin' => $request->user() ? AdminAuthority::over($request->user(), $this->resource) : false,
            // SCRUM-558: when the platform confirms the end waiting on it if nobody does -- null when nothing waits, while an
            // administrator is deciding it, or while automatic confirmation is switched off (Session::endDeadline).
            'endDeadline' => $this->endDeadline()?->toIso8601String(),
            // SCRUM-558 (M5): whether this viewer may say "Something's wrong with this session" (the server's own rule),
            // and whether an administrator is already deciding its end. Only worked out while it waits for its end; the open
            // review is read once for all of these (Session::openEndReview).
            'viewerMayDispute' => $this->status === SessionStatusEnum::held_confirmation->value
                && EnsureCanDisputeSessionEndAction::allows($this->resource, $request->user()),
            'endInReview' => $this->status === SessionStatusEnum::held_confirmation->value
                && $this->resource->hasOpenEndReview(),
            'name' => $this->name,
            'about' => $this->about,
            'type' => $this->type,
            'lng' => $showsLocation ? $this->longitude : null,
            'lat' => $showsLocation ? $this->latitude : null,
            'status' => $this->status,
            'topics' => TherapyTopicMiniResource::collection($this->topics),
            'currentTopic' => $currentTopic ? new TherapyTopicMiniResource($currentTopic) : null,
            'cases' => TherapyCaseResource::collection($this->cases),
            'startTime' => $this->start_time,
            'endTime' => $this->end_time,
            ...$payment,
            'landmark' => $showsLocation ? $this->landmark : null,
            // SCRUM-445: the viewer's own mark (never who marked it); the register only for a counsellor of the therapy
            // or group, or an uninvolved administrator (getSession logs an administrator's read).
            'viewerAttendance' => $this->when($hasAttendance, fn () => $request->user()
                ? $this->attendances->firstWhere('user_id', $request->user()->id)?->toOwnView()
                : null),
            'attendance' => $this->when(
                $hasAttendance && EnsureCanViewSessionAttendanceAction::seesRegister($this->resource, $request->user()),
                fn () => GetSessionAttendanceRegisterAction::new()->execute($this->resource),
            ),
            'isSession' => true,
            // SCRUM-613: only in a session list (SessionService::getSessions), for the chat's session picker; a gated
            // session never says (gatedArray).
            'hasMessages' => $this->when(array_key_exists('has_messages', $this->resource->getAttributes()), fn () => (bool) $this->resource->has_messages),
            'createdAt' => $this->created_at,
            // SCRUM-212: only present when the caller eager-loaded `for` -- the counsellor
            // calendar aggregate is the first consumer that needs to know which Therapy/
            // GroupTherapy a session belongs to; every other existing call site already knows its
            // one parent from context and never eager-loads this, so this stays a MissingValue
            // (omitted) for them.
            'for' => $this->whenLoaded('for', fn () => $isIndividualTherapy
                ? new TherapyMiniResource($this->for)
                : new GroupTherapyMiniResource($this->for)),
            // SCRUM-213/TT-2.6b: neither mini resource above exposes an explicit discriminator,
            // and the calendar UI needs one to route a click through to the right page
            // (therapies.get vs group.therapies.get) without inferring it from field presence.
            'forType' => $this->whenLoaded('for', fn () => $isIndividualTherapy ? 'individual' : 'group'),
            'contentGated' => false,
        ];
    }

    // The payment fields, shared by the full row and a gated one (an unpaid member still needs them to pay).
    private function paymentFields(?Transaction $viewerTransaction, bool $showsPaymentStatus, bool $isIndividualTherapy, ?User $viewer): array
    {
        return [
            'paymentType' => $this->payment_type,
            // SCRUM-263/368: null for anyone the payment isn't about -- for a group, anyone but its
            // counsellors and administrators (members use viewerPaymentStatus); for an individual
            // therapy, anyone but the client, the counsellor and administrators.
            'paymentStatus' => $showsPaymentStatus ? $this->latestTransaction?->status : null,
            // TT-7.4d-b/SCRUM-259: `paymentStatus` above is unscoped (see `viewerTransaction`'s own
            // comment) -- safe as the sole status field for an individual-Therapy session (exactly
            // one payer, so it already reads as "did I pay"), but wrong for a GroupTherapy session
            // once each member can have their own Transaction row. Additive, mirrors
            // GroupTherapyResource's identical field: usePayment.js's canPayForSession() switches to
            // this one for a group so a member's own Pay control reflects THEIR OWN payment, not
            // whichever member paid first.
            'viewerPaymentStatus' => $viewerTransaction?->status,
            // TT-7.7e/SCRUM-253 (security-engineer finding, MEDIUM): unlike TherapyResource's own
            // identical-looking field -- safe unscoped there, since an individual Therapy only
            // ever has one payer -- `latestTransaction` here is shared with GroupTherapy sessions,
            // where it can belong to a DIFFERENT member entirely (see this file's own comment on
            // `viewerTransaction` above). Exposing refundStatus unconditionally would leak one
            // member's refund outcome -- a materially more sensitive, dispute-flavored fact than a
            // generic paymentStatus -- to every other member and the counsellor.
            //
            // TT-7.4d-c/SCRUM-260: refund requests are no longer individual-Therapy-only (this
            // ticket enables the ask for group members too, since RequestRefundAction was already
            // transaction/user-scoped, not model-scoped) -- so a GroupTherapy session now gets
            // viewer-scoped refundStatus via the same $viewerTransaction as viewerPaymentStatus/
            // transactionId above, rather than withholding it entirely. Still correctly resolves to
            // null for the counsellor (never the payer, never has a $viewerTransaction) and for a
            // co-member who isn't the one who was refunded.
            'refundStatus' => $isIndividualTherapy
                ? ($showsPaymentStatus ? $this->latestTransaction?->successfulRefund?->status : null)
                : $viewerTransaction?->successfulRefund?->status,
            // TT-7.7b/SCRUM-250
            'transactionId' => $viewerTransaction?->id,
            'refundRequestStatus' => $viewerTransaction?->latestRefundRequest?->status,
            // SCRUM-620 (SCRUM-593): whether the viewer paid their own payment for it themselves -- false when a guardian
            // paid for their place (only the payer may ask for its refund: RequestRefundAction).
            'viewerIsPayer' => (bool) $viewerTransaction?->isPaidBy($viewer),
            // SCRUM-568 (SCRUM-561 M6): whether the viewer's own payment, and the refund refundStatus reports, were
            // simulated -- from those records, never from the switch (paymentsSimulated is true for every paid one while
            // it is on, a real payment made before included). Drive the refund labels.
            'paymentIsSimulated' => (bool) $viewerTransaction?->is_simulated,
            'refundIsSimulated' => (bool) ($isIndividualTherapy
                ? ($showsPaymentStatus ? $this->latestTransaction?->successfulRefund?->is_simulated : false)
                : $viewerTransaction?->successfulRefund?->is_simulated),
        ];
    }

    // SCRUM-601: a session the strict payment gate keeps from this viewer, in a list (GetGatedSessionIdsForViewerAction
    // sets contentGated): only its time, status, kind and payment details -- never its name, what it is about, its
    // topics, cases or place (a name or case can say what is talked about). The same label as "My sessions" for an
    // unpaid member. Returned before any of those are loaded.
    private function gatedArray(array $payment): array
    {
        return [
            'id' => $this->id,
            'name' => __('my_sessions.payment_needed'),
            'about' => null,
            'type' => $this->type,
            'lng' => null,
            'lat' => null,
            'status' => $this->status,
            'topics' => [],
            'currentTopic' => null,
            'cases' => [],
            'startTime' => $this->start_time,
            'endTime' => $this->end_time,
            ...$payment,
            'landmark' => null,
            'isSession' => true,
            'createdAt' => $this->created_at,
            'forType' => $this->whenLoaded('for', fn () => $this->for_type === Therapy::class ? 'individual' : 'group'),
            'contentGated' => true,
        ];
    }

    // SCRUM-345 (security review): a client who adds or confirms a session in an anonymous therapy
    // is recorded as its addedby/updatedby -- their real id went to every other member. The frontend
    // only compares these with the viewer's own id, and a masked person is never the viewer.
    // SCRUM-73: $snapshot -- they were masked when they did it (sessions.updatedby_anonymous), so a
    // member who rejoins as named isn't unmasked on what they did while anonymous. (A group session's
    // addedby is always a counsellor or an administrator, so only updatedby has one.)
    private function maskedUserId(?User $user, ?User $viewer, bool $snapshot = false): ?int
    {
        if (! $user) {
            return null;
        }

        // SCRUM-380: TherapyTrait::hidesIdentityOf() via Session::hidesIdentityOf(). SCRUM-602: and never to an outsider
        // (a signed-in non-member reading a public one, or a guest), who sees its people as "Member". (Never sent in a
        // broadcast, so no viewer is always a guest.)
        return ($snapshot || $this->hidesIdentityOf($user) || $this->showsPeopleAsMembersTo($viewer)) && ! $user->is($viewer) ? null : $user->id;
    }
}

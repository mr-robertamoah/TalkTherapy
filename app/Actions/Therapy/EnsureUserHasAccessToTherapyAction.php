<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\Actions\Transaction\EnsureStrictPaymentGateSatisfiedAction;
use App\DTOs\GetTherapyDTO;
use App\Exceptions\TherapyAccessDeniedException;
use App\Models\Counsellor;
use App\Models\Discussion;
use App\Models\Link;
use App\Models\Request;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminAuthority;

// Returns null for full access. SCRUM-73/383: when the caller allows it ($getTherapyDTO->allowPreview,
// the group's page only), someone with no other way into a private group may still see a reduced
// preview of it (GroupTherapyPreviewResource) -- the returned PREVIEW_* says why: a usable member
// invitation ($invitation, from FindUsableGroupInvitationAction), or having been a member. SCRUM-501: on a
// 1:1 therapy's page, a counsellor may see a private therapy open to offers as TherapyOfferPreviewResource
// (PREVIEW_OFFER).
class EnsureUserHasAccessToTherapyAction extends Action
{
    public const PREVIEW_INVITATION = 'invitation';

    public const PREVIEW_FORMER_MEMBER = 'former_member';

    public const PREVIEW_OFFER = 'offer';

    // SCRUM-385: never the therapy's name or id. SCRUM-499 (security review): also the answer for one that
    // doesn't exist, so a page can't be used to tell "private" from "no such therapy".
    public const DENIED = 'You are not allowed to access this therapy.';

    public const GROUP_DENIED = 'You are not allowed to access this group therapy.';

    public function execute(GetTherapyDTO $getTherapyDTO, string $type = 'therapy', ?Link $invitation = null): ?string
    {
        $therapy = $getTherapyDTO->$type;
        $user = $getTherapyDTO->user;

        if (! $therapy) {
            throw new TherapyAccessDeniedException($type === 'groupTherapy' ? self::GROUP_DENIED : self::DENIED, 422);
        }

        // SCRUM-33 (reviews): a quick help chat is the two of them only -- not guardians, not anyone
        // else -- and the same answer as any therapy they can't see.
        if ($therapy->is_therapy && $therapy->isHelpChat()) {
            if ($user && $therapy->isParticipant($user)) {
                return null;
            }

            throw new TherapyAccessDeniedException(self::deniedMessage($therapy), 422);
        }

        // SCRUM-601: a public therapy's page is open to anyone, but a client or member taking part in it is asked to pay
        // on page load exactly as in a private one (the strict gate, below). Outsiders still see the public page.
        if ($therapy->public) {
            if ($user && self::isClient($therapy, $user)) {
                EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy, $user);
            }

            return null;
        }

        // A guest (null user) can never satisfy any of the below checks -- isParticipant()
        // is non-nullable-typed, so without this explicit guard a guest on a non-public
        // therapy would fail closed only by accident, via an uncaught TypeError the calling
        // controller's generic catch block happens to redirect (SCRUM-76).
        if (! $user) {
            throw new TherapyAccessDeniedException(self::deniedMessage($therapy), 422);
        }

        // SCRUM-219/TT-7.5a: the client (the therapy's own addedby) is the only participant ever
        // subject to the strict payment gate below. Every other bypass in the big OR below
        // (counsellor, admin, guardian, invited counsellor) grants unconditional access,
        // unchanged.
        //
        // TT-7.5b-b2/SCRUM-266: widened to GroupTherapy, where "the client" isn't a single
        // addedby -- it's every member (creator or joined via the group_therapy_user pivot) who
        // is NOT also an active counsellor on the group. A counsellor is never gated regardless
        // of how they're attached (addedby, or via counsellors()), matching b0's "counsellors run
        // the group, they don't pay into it" precedent. isParticipant() already covers exactly
        // "addedby / counsellor / pivot member", so excluding the counsellor case here is
        // sufficient -- no separate pivot-membership lookup needed.
        $isClient = self::isClient($therapy, $user);

        if (
            $therapy->isParticipant($user) ||
            (
                $user->counsellor &&
                (
                    Request::query()
                        ->wherePending()
                        ->whereTo($user->counsellor)
                        ->whereHasMorph('for', [Discussion::class], function ($query) use ($therapy) {
                            $query->whereFor($therapy);
                        })
                        ->exists() ||
                    // SCRUM-499 (TT-4.43a): only an invitation TO the counsellor (the client's choice);
                    // their own offer never opens a private therapy, e.g. after it was made private.
                    $user->counsellor->hasPendingInvitationFor($therapy)
                )
            ) ||
            // SCRUM-587: an administrator only where they oversee it; a guardian keeps the guardian's access below.
            AdminAuthority::over($user, $therapy) ||
            // SCRUM-609: a guardian only through a guardianship that counts, of a client (or group creator) who is still
            // a minor -- a guardianship row stays after the ward turns 18.
            (
                $therapy->is_therapy &&
                $therapy->isGuardianOfItsMinorClient($user)
            ) ||
            (
                $therapy->is_group_therapy &&
                $user->isGuardianOfAUserFor($therapy)
            )
        ) {
            // SCRUM-220: page-load is always the PER_THERAPY-payable case (no single Session is
            // in view here) -- the PER_SESSION case is gated separately, per-Session, inside
            // MessageService (EnsureUserCanAccessTherapyContentAction), not here.
            if ($isClient) {
                EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy, $user);
            }

            return null;
        }

        // SCRUM-501 (TT-4.43c): after full access is refused, the same way as a group's previews.
        if ($therapy->is_therapy && $getTherapyDTO->allowPreview && $user->counsellor && self::mayPreviewOffer($therapy, $user->counsellor)) {
            return self::PREVIEW_OFFER;
        }

        if ($therapy->is_group_therapy && $getTherapyDTO->allowPreview) {
            if ($invitation) {
                return self::PREVIEW_INVITATION;
            }

            if ($therapy->isFormerMember($user)) {
                return self::PREVIEW_FORMER_MEMBER;
            }
        }

        throw new TherapyAccessDeniedException(self::deniedMessage($therapy), 422);
    }

    // A private therapy open to offers that this counsellor may offer on now (Therapy::acceptsOffersFrom(), the offer
    // endpoint's rule), or one still taking offers that they have already offered on -- they keep seeing what they
    // offered on (e.g. after their verification lapsed) until it is answered or closed (CloseOpenOffersOnTherapyAction
    // closes it whenever the therapy stops taking offers). Anything else gets the generic refusal.
    private static function mayPreviewOffer(Therapy $therapy, Counsellor $counsellor): bool
    {
        if ($therapy->public || ! $therapy->acceptsOffers()) {
            return false;
        }

        // SCRUM-501 review (must-fix 2): a suspended counsellor never keeps the preview through a pending offer.
        return $therapy->acceptsOffersFrom($counsellor)
            || (! $counsellor->isSuspended()
                && Request::query()->whereFor($therapy)->whereAssistanceOfferFrom($counsellor)->wherePending()->exists());
    }

    // The one taking part as the client -- a 1:1 therapy's addedby, or a group's member who isn't one of its counsellors:
    // the only participants the strict payment gate ever asks to pay.
    private static function isClient($therapy, User $user): bool
    {
        $isGroupTherapyMember = $therapy->is_group_therapy
            && $therapy->isParticipant($user)
            && ! ($user->counsellor && $therapy->isCounsellor($user->counsellor));

        return ($therapy->is_therapy && (bool) $therapy->addedby?->is($user)) || $isGroupTherapyMember;
    }

    private static function deniedMessage($therapy): string
    {
        return $therapy->is_group_therapy ? self::GROUP_DENIED : self::DENIED;
    }
}

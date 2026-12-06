<?php

namespace App\Services;

use App\Actions\Admin\RecordAdminContentReadAction;
use App\Actions\Counsellor\EnsureCounsellorOfferCapAction;
use App\Actions\CounsellorVerification\EnsureCounsellorMayTakeOnClientsAction;
use App\Actions\GroupTherapy\EnsureGroupTherapyCanBecomeAnonymousAction;
use App\Actions\Guardianship\EnsureMinorHasActiveGuardianAction;
use App\Actions\Request\SendTherapyAssistanceRequestAction;
use App\Actions\Suspension\EnsureCanActAsCounsellorAction;
use App\Actions\Therapy\CloseOpenOffersOnTherapyAction;
use App\Actions\Therapy\CreateTherapyAction;
use App\Actions\Therapy\DeleteTherapyAction;
use App\Actions\Therapy\EndTherapyAction;
use App\Actions\Therapy\EnsureCanCreateTherapyAction;
use App\Actions\Therapy\EnsureCanEndTherapyAction;
use App\Actions\Therapy\EnsureCanOpenTherapyToOffersAction;
use App\Actions\Therapy\EnsureCanSendTherapyAssistanceRequestAction;
use App\Actions\Therapy\EnsureCanSetStrictPaymentGateAction;
use App\Actions\Therapy\EnsureCanUpdateTherapyAction;
use App\Actions\Therapy\EnsureIsCounsellorAction;
use App\Actions\Therapy\EnsureIsNotACounsellorAction;
use App\Actions\Therapy\EnsureTherapyDataIsValidAction;
use App\Actions\Therapy\EnsureTherapyExistsAction;
use App\Actions\Therapy\EnsureTherapyHasNoAssistanceAction;
use App\Actions\Therapy\EnsureThereIsNoPendingRequestForCounsellorAction;
use App\Actions\Therapy\EnsureThereIsNoPendingRequestForCounsellorsAction;
use App\Actions\Therapy\EnsureUserHasAccessToTherapyAction;
use App\Actions\Therapy\GetPublicTherapyFeedAction;
use App\Actions\Therapy\PreloadTherapyListAction;
use App\Actions\Therapy\ResolveTherapyCardStateAction;
use App\Actions\Therapy\ResolveTherapySponsorAction;
use App\Actions\Therapy\UpdateTherapyAction;
use App\Actions\User\AlertGuardianAction;
use App\Actions\User\EnsureUserMeetsTherapyRequirementsAction;
use App\DTOs\AssistTherapyDTO;
use App\DTOs\CreateTherapyDTO;
use App\DTOs\GetTherapyDTO;
use App\DTOs\GuardianAlertDTO;
use App\DTOs\TherapyAssistanceRequestDTO;
use App\Enums\PaginationEnum;
use App\Exceptions\TherapyException;
use App\Models\AdminContentAccess;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\TherapyCreatedNotification;
use App\Notifications\TherapyOpenedToOffersGuardianNotification;
use App\Support\PreferenceMatch;
use App\Support\PreferenceRanking;
use App\Support\VideoJoinLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class TherapyService extends Service
{
    public function createTherapy(CreateTherapyDTO $createTherapyDTO)
    {
        EnsureUserMeetsTherapyRequirementsAction::new()->execute($createTherapyDTO->user);

        EnsureCanCreateTherapyAction::new()->execute($createTherapyDTO->user);

        EnsureTherapyDataIsValidAction::new()->execute($createTherapyDTO);

        // SCRUM-500: opening it to offers at creation (a minor needs an active guardian).
        EnsureCanOpenTherapyToOffersAction::new()->execute($createTherapyDTO);

        // SCRUM-359: before anything is created (the request to them is refused too, later).
        EnsureCanActAsCounsellorAction::new()->execute($createTherapyDTO->counsellor, asTarget: true);
        // SCRUM-31: nor to a counsellor who isn't currently verified.
        EnsureCounsellorMayTakeOnClientsAction::new()->execute($createTherapyDTO->counsellor, asTarget: true);

        $therapy = CreateTherapyAction::new()->execute($createTherapyDTO);

        AlertGuardianAction::new()->execute(
            GuardianAlertDTO::new()->fromArray([
                'user' => $createTherapyDTO->user,
                'notification' => new TherapyCreatedNotification($therapy),
                // TT-4.10b/SCRUM-291: safe to always pass -- CreateTherapyAction's only creation
                // path always sets addedby to $createTherapyDTO->user, so this record's snapshot
                // always corresponds to the same person being alerted about here.
                'for' => $therapy,
            ])
        );

        SendTherapyAssistanceRequestAction::new()->execute(
            TherapyAssistanceRequestDTO::new()->fromArray([
                'from' => $createTherapyDTO->user,
                'to' => $createTherapyDTO->counsellor,
                'for' => $therapy,
            ])
        );

        if ($therapy->open_to_offers) {
            $this->tellGuardiansOpenedToOffers($therapy);
        }

        return $therapy;
    }

    public function updateTherapy(CreateTherapyDTO $createTherapyDTO)
    {
        EnsureTherapyExistsAction::new()->execute($createTherapyDTO);

        EnsureCanUpdateTherapyAction::new()->execute($createTherapyDTO);

        EnsureCanSetStrictPaymentGateAction::new()->execute($createTherapyDTO);

        // SCRUM-288: settings can't change while the therapy is paused for a missing guardian.
        EnsureMinorHasActiveGuardianAction::new()->execute($createTherapyDTO->user, $createTherapyDTO->therapy);

        EnsureTherapyDataIsValidAction::new()->execute($createTherapyDTO);

        // SCRUM-500: saved under the therapy's row lock -- the lock a counsellor's offer re-checks under
        // (sendAssistanceRequest) -- so turning offers off (or making a public therapy private) and an offer sent at
        // the same moment can't leave that offer pending. Lock order: the therapy row, then (SCRUM-334) its Session
        // rows, the order a group's update takes (GroupTherapyService::updateGroupTherapy); then the request rows.
        $turnsOn = EnsureCanOpenTherapyToOffersAction::turnsOn($createTherapyDTO);

        $therapy = DB::transaction(function () use ($createTherapyDTO) {
            $therapy = $createTherapyDTO->therapy;
            Therapy::query()->lockForUpdate()->findOrFail($therapy->id, ['id']);

            // SCRUM-334 (security review): the same rule and lock as a group -- no turning anonymity on while
            // a video call is live, decided under the Session-row lock a join takes.
            if ($createTherapyDTO->anonymous) {
                VideoJoinLock::lockSessionRows($therapy);
            }

            $therapy->refresh();

            if ($createTherapyDTO->anonymous) {
                EnsureGroupTherapyCanBecomeAnonymousAction::new()->execute($therapy, $createTherapyDTO->anonymous);
            }

            EnsureCanOpenTherapyToOffersAction::new()->execute($createTherapyDTO, fresh: true);

            $acceptedOffers = $therapy->acceptsOffers();
            $therapy = UpdateTherapyAction::new()->execute($createTherapyDTO);
            $this->closeOffersIfNoLongerAccepted($therapy, $acceptedOffers);

            return $therapy;
        });

        if ($turnsOn && $therapy->open_to_offers) {
            $this->tellGuardiansOpenedToOffers($therapy);
        }

        return $therapy;
    }

    // SCRUM-500 (TT-4.43b): a minor client's active guardian turns "open to offers" off -- off only, never on (the
    // request validates it is false, and only false is ever written here). Kept apart from updateTherapy(), like
    // updateStrictPaymentGate(): EnsureCanUpdateTherapyAction would hand a guardian every other setting, and this
    // writes the one column. A missing therapy, a help chat, and anyone but an active guardian of its client get the
    // same refusal. Under the therapy lock, like updateTherapy(); turning off something already off changes nothing.
    public function closeToOffersAsGuardian(CreateTherapyDTO $createTherapyDTO)
    {
        EnsureTherapyExistsAction::new()->execute($createTherapyDTO);

        $therapy = $createTherapyDTO->therapy;
        $client = $therapy->addedby;

        if ($therapy->isHelpChat() || ! $client instanceof User || ! $createTherapyDTO->user->isActiveGuardianOf($client)) {
            throw TherapyException::notAllowed();
        }

        return DB::transaction(function () use ($therapy) {
            Therapy::query()->lockForUpdate()->findOrFail($therapy->id, ['id']);
            $therapy->refresh();

            if (! $therapy->open_to_offers) {
                return $therapy;
            }

            $acceptedOffers = $therapy->acceptsOffers();
            $therapy->update(['open_to_offers' => false]);
            $this->closeOffersIfNoLongerAccepted($therapy, $acceptedOffers);

            return $therapy;
        });
    }

    // SCRUM-500: a therapy that accepted offers and no longer does closes the pending ones. Under the therapy lock.
    private function closeOffersIfNoLongerAccepted(Therapy $therapy, bool $acceptedOffers): void
    {
        if ($acceptedOffers && ! $therapy->acceptsOffers()) {
            CloseOpenOffersOnTherapyAction::new()->execute($therapy);
        }
    }

    // SCRUM-500 (the user's decision): a minor's guardians are told when their therapy is opened to offers -- the
    // active ones (who can turn it off). Sent after commit (the notification's afterCommit). Nothing for an adult.
    private function tellGuardiansOpenedToOffers(Therapy $therapy): void
    {
        $client = $therapy->addedby;

        if (! $client instanceof User || $client->isAdult()) {
            return;
        }

        $guardians = User::query()->whereIn('id', $client->activeGuardianships()->select('guardianship.guardian_id'))->get();

        if ($guardians->isNotEmpty()) {
            Notification::send($guardians, new TherapyOpenedToOffersGuardianNotification($therapy));
        }
    }

    // SCRUM-221/TT-7.5a: a separate, narrow entry point for the strict-payment-gate toggle,
    // deliberately NOT going through EnsureCanUpdateTherapyAction/updateTherapy() above.
    // EnsureCanUpdateTherapyAction only recognizes the therapy's addedby (creator) or a counsellor
    // who happens to BE the addedby (the "a counsellor created this therapy" case) -- it has no
    // branch for the normal flow of "a counsellor got ASSIGNED via counsellor_id after a client
    // created the therapy", so the assigned counsellor can never reach updateTherapy() at all for
    // an ordinary client-created therapy (found via live Playwright testing, not a unit test,
    // since EnsureCanSetStrictPaymentGateAction's own tests only ever exercised it in isolation).
    // EnsureCanSetStrictPaymentGateAction is already a complete, self-contained authorization
    // check (admin or the assigned counsellor) for this one field, so it doesn't need
    // EnsureCanUpdateTherapyAction's blessing too -- and deliberately shouldn't get it, since
    // broadening EnsureCanUpdateTherapyAction itself to recognize the assigned counsellor would
    // hand them write access to every other therapy field (name, background story, pricing, ...),
    // a materially larger authorization change this ticket has no reason to make.
    //
    // Also deliberately skips EnsureTherapyDataIsValidAction (unlike updateTherapy() above), so
    // -- unlike every other therapy field -- this setting stays toggleable after the therapy has
    // ended. Accepted as a low-risk gap (an ended therapy has no further sessions/access left to
    // gate) rather than adding a narrow one-line status check for a single field's sake.
    public function updateStrictPaymentGate(CreateTherapyDTO $createTherapyDTO)
    {
        EnsureTherapyExistsAction::new()->execute($createTherapyDTO);

        EnsureCanSetStrictPaymentGateAction::new()->execute($createTherapyDTO);

        // SCRUM-288: settings can't change while the therapy is paused for a missing guardian.
        EnsureMinorHasActiveGuardianAction::new()->execute($createTherapyDTO->user, $createTherapyDTO->therapy);

        return UpdateTherapyAction::new()->execute($createTherapyDTO);
    }

    public function endTherapy(CreateTherapyDTO $createTherapyDTO)
    {
        EnsureTherapyExistsAction::new()->execute($createTherapyDTO);

        EnsureCanUpdateTherapyAction::new()->execute($createTherapyDTO);

        EnsureCanEndTherapyAction::new()->execute($createTherapyDTO);

        return EndTherapyAction::new()->execute($createTherapyDTO);
    }

    public function deleteTherapy(CreateTherapyDTO $createTherapyDTO)
    {
        EnsureTherapyExistsAction::new()->execute($createTherapyDTO);

        EnsureCanUpdateTherapyAction::new()->execute($createTherapyDTO);

        return DeleteTherapyAction::new()->execute($createTherapyDTO);
    }

    public function getTherapy(GetTherapyDTO $getTherapyDTO)
    {
        // SCRUM-499: a missing therapy gets the same refusal as a private one (the access action checks both).
        EnsureUserHasAccessToTherapyAction::new()->execute($getTherapyDTO);

        // SCRUM-360 (security review): a private therapy's page shows its background story.
        RecordAdminContentReadAction::new()->execute($getTherapyDTO->user, AdminContentAccess::THERAPY, $getTherapyDTO->therapy, $getTherapyDTO->therapy);

        // TODO load relationships for efficiency
        return $getTherapyDTO->therapy;
    }

    public function getTherapies(User $user)
    {
        // SCRUM-33: a quick help chat is seen through the help chat only.
        $query = Therapy::query()->withoutHelpChats();

        $query->whereParticipant($user);

        $query->orderByDesc('created_at');

        // SCRUM-180: the "Sponsored" badge on their own.
        return ResolveTherapySponsorAction::new()->execute($query->paginate(PaginationEnum::homePagination->value), $user);
    }

    public function getRecentTherapies(?User $user)
    {
        if (is_null($user)) {
            return [];
        }

        return ResolveTherapySponsorAction::new()->execute(Therapy::query()
            ->withoutHelpChats()
            ->whereParticipant($user)
            ->orderBy('created_at', 'desc')
            ->limit(3)
            ->get(), $user);
    }

    public function sendAssistanceRequest(AssistTherapyDTO $assistTherapyDTO)
    {
        EnsureTherapyExistsAction::new()->execute($assistTherapyDTO);

        $isClient = $assistTherapyDTO->therapy->isUser($assistTherapyDTO->user);
        $offering = $isClient ? null : $assistTherapyDTO->user->counsellor;

        // SCRUM-500: a counsellor offering is told first about their own standing (suspended, SCRUM-359; not currently
        // verified, SCRUM-31) -- about themselves, so it reveals nothing about the therapy. The offer rule
        // (Therapy::acceptsOffersFrom()) asks both again from the memoised answers, and refuses generically.
        if ($offering) {
            EnsureCanActAsCounsellorAction::new()->execute($offering);
            EnsureCounsellorMayTakeOnClientsAction::new()->execute($offering);
        }

        EnsureCanSendTherapyAssistanceRequestAction::new()->execute($assistTherapyDTO);

        // SCRUM-288: no new counsellor is asked in while the therapy is paused for a missing guardian.
        EnsureMinorHasActiveGuardianAction::new()->execute($assistTherapyDTO->user, $assistTherapyDTO->therapy);

        EnsureTherapyHasNoAssistanceAction::new()->execute($assistTherapyDTO);

        if ($isClient) {

            EnsureIsNotACounsellorAction::new()->execute($assistTherapyDTO);

            EnsureThereIsNoPendingRequestForCounsellorsAction::new()->execute($assistTherapyDTO);

            // SCRUM-31: only currently verified counsellors are asked in.
            foreach ($assistTherapyDTO->counsellors as $counsellor) {
                EnsureCounsellorMayTakeOnClientsAction::new()->execute($counsellor, asTarget: true);
            }

            foreach ($assistTherapyDTO->counsellors as $counsellor) {
                SendTherapyAssistanceRequestAction::new()->execute(
                    TherapyAssistanceRequestDTO::new()->fromArray([
                        'from' => $assistTherapyDTO->user,
                        'to' => $counsellor,
                        'for' => $assistTherapyDTO->therapy,
                    ])
                );
            }

            return;
        }

        EnsureIsCounsellorAction::new()->execute($assistTherapyDTO);

        // SCRUM-394: the cap check and the new request together, under the counsellor's lock (a hard cap); the pending
        // check inside too, so a double submit sends one.
        // SCRUM-500: the therapy's row first (the accept path's order -- therapy, then counsellor -- and a group
        // offer's), then the counsellor's, both before any plain read. The offer rule is asked again on the locked row:
        // a therapy turned away from offers meanwhile (updateTherapy closes pending offers under this lock) refuses.
        DB::transaction(function () use ($assistTherapyDTO) {
            $therapy = Therapy::query()->lockForUpdate()->findOrFail($assistTherapyDTO->therapy->id);
            EnsureCounsellorOfferCapAction::lockCounsellor($assistTherapyDTO->user->counsellor);

            if (! $therapy->acceptsOffersFrom($assistTherapyDTO->user->counsellor, fresh: true)) {
                throw TherapyException::notAllowed();
            }

            EnsureThereIsNoPendingRequestForCounsellorAction::new()->execute($assistTherapyDTO);
            EnsureCounsellorOfferCapAction::new()->execute($assistTherapyDTO->user->counsellor);

            SendTherapyAssistanceRequestAction::new()->execute(
                TherapyAssistanceRequestDTO::new()->fromArray([
                    'from' => $assistTherapyDTO->user->counsellor,
                    'to' => $therapy->addedby,
                    'for' => $therapy,
                ])
            );
        });
    }

    // The Home page's public therapies. Public only, always, and each narrowing a grouped AND (an
    // ungrouped orWhereNot here once listed other people's PRIVATE therapies to every signed-in user).
    // SCRUM-113: ranked by the viewer's preferences (a counsellor by their profile), in a seeded
    // order that stays the same for the visit.
    public function getRandomTherapies(?User $user, mixed $seed = null)
    {
        $seed = PreferenceRanking::seed($seed);

        $query = Therapy::query()->publicForOutsider($user);

        PreferenceRanking::apply($query, PreferenceMatch::forTherapiesViewedBy($user), $seed);

        $page = PreloadTherapyListAction::new()->execute(
            $query->paginate(PaginationEnum::preferencesPagination->value)->appends(['seed' => $seed])
        );

        ResolveTherapySponsorAction::new()->execute($page, $user);

        return ResolveTherapyCardStateAction::new()->execute($page, $user);
    }

    public function getCounsellorTherapies(?User $user)
    {
        if (! $user->counsellor) {
            return [];
        }

        // SCRUM-33: the ORs grouped, so leaving quick help chats out applies to all of them.
        $query = Therapy::query()->withoutHelpChats()->where(function ($query) use ($user) {
            $query->where('counsellor_id', $user->counsellor->id);

            $query->orWhere(function ($query) use ($user) {
                $query->whereHas('discussions', function ($query) use ($user) {
                    $query->whereHas('counsellors', function ($query) use ($user) {
                        $query->where('counsellor_id', $user->counsellor->id);
                    });
                });
            });

            $query->orWhere(function ($query) use ($user) {
                $query->whereHas('discussions', function ($query) use ($user) {
                    $query->whereHas('requests', function ($query) use ($user) {
                        $query
                            ->wherePending()
                            ->whereTo($user->counsellor);
                    });
                });
            });

            $query->orWhereHas('requests', function ($query) use ($user) {
                $query
                    ->wherePending()
                    ->whereTo($user->counsellor);
            });
        });

        $query->latest();

        return $query->paginate(PaginationEnum::preferencesPagination->value);
    }

    public function getUserTherapies(?User $user)
    {
        if (! $user) {
            return [];
        }

        $query = Therapy::query()->withoutHelpChats();

        $query->where('addedby_id', $user->id);
        $query->where('addedby_type', User::class);

        $query->latest();

        return ResolveTherapySponsorAction::new()->execute($query->paginate(PaginationEnum::preferencesPagination->value), $user);
    }

    public function getWardTherapies(?User $user)
    {
        if (! $user) {
            return [];
        }

        // SCRUM-33: a ward's quick help chat isn't shown to guardians (the user's decision).
        $query = Therapy::query()->withoutHelpChats();

        $query->whereHasMorph('addedby', [User::class], function ($query) use ($user) {
            $query->whereHas('guardians', function ($query) use ($user) {
                $query->where('guardian_id', $user->id);
            });
        });

        $query->latest();

        return $query->paginate(PaginationEnum::preferencesPagination->value);
    }

    // SCRUM-113: the Public Therapies page -- public therapies and groups together, ranked and paged
    // in SQL (it used to load every one into memory and shuffle them on each request).
    public function getPublicTherapies(?User $user, mixed $seed = null)
    {
        return GetPublicTherapyFeedAction::new()->execute($user, PreferenceRanking::seed($seed));
    }
}

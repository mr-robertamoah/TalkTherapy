<?php

namespace App\Actions\Counsellor;

use App\Actions\Action;
use App\Actions\GroupTherapy\PreloadGroupTherapyListAction;
use App\Actions\Payout\GetCounsellorPayoutOverviewAction;
use App\Actions\Request\PreloadRequestListAction;
use App\Actions\Session\GetCounsellorCalendarSessionsAction;
use App\Actions\SessionAttendance\EnsureCanRecordSessionAttendanceAction;
use App\Actions\SessionAttendance\GetSessionAttendanceRosterAction;
use App\Actions\Therapy\GetPublicTherapyFeedAction;
use App\Actions\Therapy\GetTherapiesOpenToOffersAction;
use App\Actions\Therapy\PreloadTherapyListAction;
use App\DTOs\GetCounsellorCalendarSessionsDTO;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Http\Resources\GroupTherapyMiniResource;
use App\Http\Resources\PublicTherapyResource;
use App\Http\Resources\RequestResource;
use App\Http\Resources\SessionResource;
use App\Http\Resources\TherapyMiniResource;
use App\Http\Resources\TherapyOfferPreviewResource;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Request;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Support\CounsellorVerification;
use App\Support\PreferenceRanking;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

// SCRUM-391 (the user's decisions): a counsellor's own dashboard, first version -- six blocks, each
// bounded (the first SHOWN items and how many there are in all), from the same actions and resources
// the rest of the app uses, so masking (anonymous clients, paused minors) is exactly as elsewhere.
// Only for the counsellor themselves ($viewer is their account).
class GetCounsellorDashboardAction extends Action
{
    public const SHOWN = 5;

    // SCRUM-518: today's agenda shows more than the other blocks -- a full day's sessions, then a link to the calendar.
    public const TODAY_SHOWN = 10;

    public function execute(Counsellor $counsellor, User $viewer): array
    {
        $sessions = $this->sessions($viewer);

        return [
            'needsAction' => $this->needsAction($counsellor, $sessions),
            'today' => $this->today($sessions),
            'upcomingSessions' => $this->upcomingSessions($sessions),
            'current' => $this->current($counsellor),
            'verification' => CounsellorVerification::projection($counsellor, $viewer),
            'earnings' => $this->earnings($counsellor),
            // Only while they can take anyone on (SCRUM-31).
            'couldHelp' => $counsellor->isVerified() ? $this->couldHelp($viewer) : null,
            // SCRUM-501: private therapies open to offers -- only while they may take on clients (verified, not suspended).
            'openToOffers' => $counsellor->mayTakeOnClients() ? $this->openToOffers($counsellor, $viewer) : null,
            // SCRUM-33: "available for urgent help" (it lapses on its own).
            'urgentHelp' => [
                'availableUntil' => $counsellor->isAvailableForUrgentHelp() ? $counsellor->urgent_help_available_until->toIso8601String() : null,
                'canBeAvailable' => $counsellor->isVerified() && ! $counsellor->isSuspended(),
                'hours' => (int) config('help.availability_hours'),
            ],
        ];
    }

    // SCRUM-518: one calendar read covers every session block -- from whichever is earlier, the start of today or the
    // oldest session whose attendance may still be marked (EnsureCanRecordSessionAttendanceAction::closesAt()), to
    // a week from now. "Today" is the app's timezone: no user has one of their own (the calendar uses the same clock).
    private function sessions(User $viewer): Collection
    {
        $from = now()->startOfDay()->min(now()->subHours((int) config('limits.attendance_window_hours')));

        return GetCounsellorCalendarSessionsAction::new()->execute(GetCounsellorCalendarSessionsDTO::new()->fromArray([
            'user' => $viewer,
            'startDate' => $from,
            'endDate' => now()->addDays(7),
        ]));
    }

    // What waits on them: pending requests they answer (Request::scopeAwaitingCounsellor(), a compensation offer from
    // an organisation included), and (SCRUM-518) in-person sessions whose attendance they can mark and someone's is
    // still unmarked. `total` is everything; `requestsTotal` and `attendance.total` its two parts.
    private function needsAction(Counsellor $counsellor, Collection $sessions): array
    {
        $query = Request::query()->awaitingCounsellor($counsellor);
        $requests = (clone $query)->latest('id')->limit(self::SHOWN)->get();
        PreloadRequestListAction::new()->execute($requests);
        $requestsTotal = $query->count();

        $attendance = $this->attendanceToMark($sessions);

        return [
            'total' => $requestsTotal + $attendance->count(),
            'requestsTotal' => $requestsTotal,
            'items' => RequestResource::collection($requests)->resolve(),
            'attendance' => [
                'total' => $attendance->count(),
                'items' => SessionResource::collection($attendance->take(self::SHOWN))->resolve(),
            ],
        ];
    }

    // In-person sessions of theirs that have started, whose marking window is still open
    // (EnsureCanRecordSessionAttendanceAction's own rules), with someone on the register not yet marked. The roster
    // is worked out per session, but only for the few in-person sessions inside that window.
    private function attendanceToMark(Collection $sessions): Collection
    {
        $candidates = $sessions->filter(fn (Session $session) => $session->type === SessionTypeEnum::in_person->value
            && $session->for
            && ! in_array($session->status, EnsureCanRecordSessionAttendanceAction::FINAL_STATUSES, true)
            && now()->greaterThanOrEqualTo($session->start_time)
            && now()->lessThanOrEqualTo(EnsureCanRecordSessionAttendanceAction::closesAt($session)));

        if ($candidates->isEmpty()) {
            return $candidates->values();
        }

        (new EloquentCollection($candidates->all()))->loadMissing('attendances');
        $roster = GetSessionAttendanceRosterAction::new();

        return $candidates
            ->filter(fn (Session $session) => $roster->execute($session)->contains(fn (array $member) => ! $member['attendance']))
            ->values();
    }

    // SCRUM-518: every session of theirs starting today (app timezone), earliest first -- the page offers Join or Open.
    private function today(Collection $sessions): array
    {
        $today = $sessions
            ->filter(fn (Session $session) => $session->start_time->between(now()->startOfDay(), now()->endOfDay()))
            ->values();

        return ['total' => $today->count(), 'items' => SessionResource::collection($today->take(self::TODAY_SHOWN))->resolve()];
    }

    // After today, up to a week from now (today's are in their own block).
    private function upcomingSessions(Collection $sessions): array
    {
        $upcoming = $sessions
            ->filter(fn (Session $session) => $session->start_time->greaterThan(now()->endOfDay())
                && $session->start_time->lessThanOrEqualTo(now()->addDays(7)))
            ->values();

        return ['total' => $upcoming->count(), 'items' => SessionResource::collection($upcoming->take(self::SHOWN))->resolve()];
    }

    // The therapies they're assigned to and the groups they're active on or created -- not ended
    // (the user's decision: only active ones; pending invitations are under "needs your action").
    private function current(Counsellor $counsellor): array
    {
        $therapies = Therapy::query()->withoutHelpChats()
            ->where('counsellor_id', $counsellor->id)
            ->where('status', '!=', TherapyStatusEnum::ended->value);
        $groups = GroupTherapy::query()
            ->where('status', '!=', TherapyStatusEnum::ended->value)
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('addedby_type', Counsellor::class)->where('addedby_id', $counsellor->id))
                ->orWhereHas('counsellors', fn ($query) => $query
                    ->whereKey($counsellor->id)
                    ->where('counsellor_group_therapy.state', CounsellorGroupTherapyStateEnum::active->value)));

        $therapyRows = PreloadTherapyListAction::new()->execute((clone $therapies)->latest('updated_at')->limit(self::SHOWN)->get());
        $groupRows = PreloadGroupTherapyListAction::new()->execute((clone $groups)->latest('updated_at')->limit(self::SHOWN)->get());

        return [
            'therapies' => ['total' => $therapies->count(), 'items' => TherapyMiniResource::collection($therapyRows)->resolve()],
            'groups' => ['total' => $groups->count(), 'items' => GroupTherapyMiniResource::collection($groupRows)->resolve()],
        ];
    }

    // At a glance: what they can withdraw now, in which currency, whether payouts are on hold, and
    // their last payout -- the full overview is on their profile.
    private function earnings(Counsellor $counsellor): array
    {
        $overview = GetCounsellorPayoutOverviewAction::new()->execute($counsellor);
        $last = $overview['payoutHistory']->resolve()[0] ?? null;

        return [
            'availableAmount' => $overview['availableAmount'],
            'currency' => $overview['currency'],
            'minimumPayoutAmount' => $overview['minimumPayoutAmount'],
            'onHold' => $overview['onHold'],
            'hasPayoutDestination' => (bool) $overview['payoutAccount'],
            'lastPayout' => $last,
            'commissionFreeNotice' => $overview['commissionFreeNotice'],
        ];
    }

    // Public therapies and groups that need a counsellor, ranked by their profile (SCRUM-113), with
    // each card's "Offer to help".
    private function couldHelp(User $viewer): array
    {
        $page = GetPublicTherapyFeedAction::new()->execute($viewer, PreferenceRanking::seed(null), self::SHOWN, needsCounsellor: true);

        return ['total' => $page->total(), 'items' => PublicTherapyResource::collection($page->items())->resolve()];
    }

    // The first page of the counsellor-only list (GetTherapiesOpenToOffersAction), with the seed the section sends back to
    // load more from counsellor.open_to_offers in the same order.
    private function openToOffers(Counsellor $counsellor, User $viewer): array
    {
        $seed = PreferenceRanking::seed(null);
        $page = GetTherapiesOpenToOffersAction::new()->execute($counsellor, $viewer, $seed);

        return [
            'total' => $page->total(),
            'seed' => $seed,
            'hasMore' => $page->hasMorePages(),
            'items' => TherapyOfferPreviewResource::collection($page->items())->resolve(),
        ];
    }
}

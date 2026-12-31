<?php

namespace App\Support;

use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\HelpRequestStatusEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Contact;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\HelpRequest;
use App\Models\Report;
use App\Models\Session;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

// SCRUM-555 (review): what an administrator might be involved in, found in SQL, so an admin list can leave out the
// rows they're involved in BEFORE paging -- full pages, and a total that says nothing (AdminSearch::withoutInvolved()
// reads a capped number of matches instead, and stays for free-text search). Each finder here is a SUPERSET of the
// models' own rule (Suspension::involves(), Report::involves(), SafetyFlag::involvesAdmin(),
// TherapyTrait::involvesInOversight()); a caller checks the candidates exactly with that rule.
//
// "People" are the viewer and their wards; "counsellors" are every counsellor profile (deleted too) of those people.
final class AdminInvolvement
{
    /** @return array<int, int> the viewer's id and their wards' */
    // Read from the database, not User::wardIds() (cached on the User instance for its lifetime): forgetAll()/careChanged()
    // must make a guardianship made later in the same request count, whichever instance asks (SCRUM-587 M3 re-check).
    public static function people(User $viewer): array
    {
        return self::remember("people:{$viewer->id}", fn () => $viewer->wards()->pluck('ward_id')->map(fn ($id) => (int) $id)->push((int) $viewer->id)->unique()->values()->all());
    }

    /** @return array<int, int> */
    public static function counsellorIds(User $viewer): array
    {
        return self::remember("counsellors:{$viewer->id}", fn () => Counsellor::withTrashed()->whereIn('user_id', self::people($viewer))->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    // SCRUM-587: the OPPOSITE direction to counsellorIds() above. counsellorIds() is the counsellor profiles the viewer
    // (or a ward) HAS; this is the counsellors CARING FOR the viewer or a ward right now -- whom an administrator must
    // not act on (verify, revoke, recognise, suspend, pay out...: AdminAuthority::overCounsellor()). Active care only
    // (the user's decision: the lock lifts once all that care has ended):
    //  - an individual therapy whose client is one of these people, not ended (status ENDED) and not deleted: its current
    //    counsellor (counsellor_id -- an accepted assistance request is what sets it, so pending ones never count);
    //  - a group, not ended and not deleted, that one of these people created as a client or is a current member of
    //    (left_at null): its ACTIVE counsellors (counsellor_group_therapy.state ACTIVE -- an accepted group assistance
    //    request is what adds that row) and a counsellor who created it.
    /** @return array<int, int> */
    public static function careCounsellorIds(User $viewer): array
    {
        return self::remember("care_counsellors:{$viewer->id}", function () use ($viewer) {
            $people = self::people($viewer);
            $notEnded = fn ($query) => $query->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', TherapyStatusEnum::ended->value));

            $therapyCounsellors = Therapy::query()
                ->where('addedby_type', User::class)->whereIn('addedby_id', $people)
                ->where($notEnded)
                ->whereNotNull('counsellor_id')
                ->pluck('counsellor_id');

            $groups = GroupTherapy::query()->select('id')
                ->where($notEnded)
                ->where(fn ($query) => $query
                    ->where(fn ($query) => $query->where('addedby_type', User::class)->whereIn('addedby_id', $people))
                    ->orWhereIn('id', DB::table('group_therapy_user')->select('group_therapy_id')->whereIn('user_id', $people)->whereNull('left_at')));

            $groupCounsellors = DB::table('counsellor_group_therapy')
                ->whereIn('group_therapy_id', $groups)
                ->where('state', CounsellorGroupTherapyStateEnum::active->value)
                ->pluck('counsellor_id');

            $groupCreators = GroupTherapy::query()
                ->whereIn('id', $groups)
                ->where('addedby_type', Counsellor::class)
                ->pluck('addedby_id');

            return $therapyCounsellors->concat($groupCounsellors)->concat($groupCreators)
                ->map(fn ($id) => (int) $id)->unique()->values()->all();
        });
    }

    // SCRUM-587 (M3): the accounts behind careCounsellorIds() -- for rules that see a person, not a counsellor profile
    // (a suspension, a reported person).
    /** @return array<int, int> */
    public static function careCounsellorUserIds(User $viewer): array
    {
        return self::remember("care_counsellor_users:{$viewer->id}", fn () => ($ids = self::careCounsellorIds($viewer)) === []
            ? []
            : Counsellor::withTrashed()->whereKey($ids)->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
    }

    // SCRUM-587 (M3 review): the ONE party rule. Someone an administrator is too close to act on: they and their wards
    // (people()), their own and their wards' counsellor profiles (counsellorIds()), the counsellors caring for them or a
    // ward right now (careCounsellorIds()) and those counsellors' accounts (careCounsellorUserIds()). Requests, support
    // messages and an admin's power over a person's account all ask this, from these once-a-request id lists.
    /** @return array<int, int> */
    public static function partyUserIds(User $viewer): array
    {
        return self::remember("party_users:{$viewer->id}", fn () => array_values(array_unique([...self::people($viewer), ...self::careCounsellorUserIds($viewer)])));
    }

    /** @return array<int, int> */
    public static function partyCounsellorIds(User $viewer): array
    {
        return self::remember("party_counsellors:{$viewer->id}", fn () => array_values(array_unique([...self::counsellorIds($viewer), ...self::careCounsellorIds($viewer)])));
    }

    // Whether a morph (a request's from/for, a message's sender) is one of their parties.
    public static function isParty(User $viewer, ?string $type, mixed $id): bool
    {
        return match ($type) {
            User::class => in_array((int) $id, self::partyUserIds($viewer), true),
            Counsellor::class => in_array((int) $id, self::partyCounsellorIds($viewer), true),
            default => false,
        };
    }

    // SCRUM-587 (M3 review): the organisations they or a ward run (organisation administrators), belong to as an active
    // member, or work with through an active affiliation of their own or a ward's counsellor profile -- a platform
    // administrator doesn't act on these (AdminAuthority::refuseIfOwnOrganization, organisation requests and payments).
    /** @return array<int, int> */
    public static function organizationIds(User $viewer): array
    {
        return self::remember("organizations:{$viewer->id}", function () use ($viewer) {
            $people = self::people($viewer);

            return DB::table('organization_admins')->whereIn('user_id', $people)->pluck('organization_id')
                ->concat(DB::table('organization_members')->whereIn('user_id', $people)->where('status', OrganizationMemberStatusEnum::active->value)->pluck('organization_id'))
                ->concat(DB::table('organization_counsellors')->whereIn('counsellor_id', self::counsellorIds($viewer) ?: [0])->where('status', OrganizationCounsellorStatusEnum::active->value)->pluck('organization_id'))
                ->map(fn ($id) => (int) $id)->unique()->values()->all();
        });
    }

    // SCRUM-587 (M3 review): the support messages they might be involved in (Contact::involvesAdmin), in SQL -- a
    // superset the caller narrows with that rule: sent by one of their parties (deleted counsellor profiles too), or about
    // a therapy, group or session (deleted too) they might be involved in.
    public static function contactIds(User $viewer): Builder
    {
        $therapies = self::therapyIds($viewer);
        $groups = self::groupIds($viewer);

        return Contact::query()->select('contacts.id')->where(fn (Builder $query) => $query
            ->where(fn ($q) => $q->where('addedby_type', User::class)->whereIn('addedby_id', self::partyUserIds($viewer)))
            ->orWhere(fn ($q) => $q->where('addedby_type', Counsellor::class)->whereIn('addedby_id', self::partyCounsellorIds($viewer) ?: [0]))
            ->orWhere(fn ($q) => $q->where('about_type', Therapy::class)->whereIn('about_id', $therapies))
            ->orWhere(fn ($q) => $q->where('about_type', GroupTherapy::class)->whereIn('about_id', $groups))
            ->orWhere(fn ($q) => $q->where('about_type', Session::class)->whereIn('about_id', Session::withTrashed()->select('id')->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('for_type', Therapy::class)->whereIn('for_id', $therapies))
                ->orWhere(fn ($q) => $q->where('for_type', GroupTherapy::class)->whereIn('for_id', $groups))))));
    }

    // SCRUM-587 (M3 review): forget what was worked out about who cares for whom, after something in this request
    // changed it (a therapy or group created, ended or deleted, a member or counsellor added or gone, a guardianship) --
    // the model events and pivot writes that change care call this (AppServiceProvider, AddGroupTherapyMemberAction...).
    public static function careChanged(): void
    {
        self::forgetAll();
    }

    // SCRUM-587 (M3): therapyIds() / groupIds() as ids, once a request -- AdminAuthority::over()'s quick "not involved"
    // answer. A superset of TherapyTrait::involvesInOversight(): created by (a client), counselled by, or (a group) with a
    // member -- former too -- who is them or a ward; a ward's therapy is created by the ward.
    /** @return array<int, int> */
    public static function careSubjectIds(User $viewer, string $type): array
    {
        return self::remember("care_subjects:{$viewer->id}:{$type}", fn () => ($type === GroupTherapy::class ? self::groupIds($viewer) : self::therapyIds($viewer))
            ->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    // The ids of every individual therapy (deleted too) they created or counsel.
    public static function therapyIds(User $viewer): Builder
    {
        $counsellors = self::counsellorIds($viewer);

        return Therapy::withTrashed()->select('id')->where(fn ($query) => $query
            ->where(self::createdBy($viewer))
            ->orWhereIn('counsellor_id', $counsellors));
    }

    // The ids of every group (deleted too) they created, counsel or belong to (former members too).
    public static function groupIds(User $viewer): Builder
    {
        return GroupTherapy::withTrashed()->select('id')->where(fn ($query) => $query
            ->where(self::createdBy($viewer))
            ->orWhereIn('id', DB::table('group_therapy_user')->select('group_therapy_id')->whereIn('user_id', self::people($viewer)))
            ->orWhereIn('id', DB::table('counsellor_group_therapy')->select('group_therapy_id')->whereIn('counsellor_id', self::counsellorIds($viewer))));
    }

    // The ids of every report they might be involved in (Report::involves()): reported by them, naming them, about an
    // urgent help request of theirs (or, with a counsellor profile, any still waiting -- "on call"), about a therapy,
    // group or session they take part in, or about something of a type with no rule here (kept: checked exactly).
    public static function reportIds(User $viewer): Builder
    {
        $people = self::people($viewer);
        $counsellors = self::counsellorIds($viewer);
        // data.userId / data.counsellorId may be stored as numbers or strings.
        $asJson = fn (array $ids) => [...$ids, ...array_map('strval', $ids)];
        $known = [HelpRequest::class, Therapy::class, GroupTherapy::class, Session::class];

        return Report::query()->select('id')->where(fn ($query) => $query
            ->where(fn ($query) => $query->where('addedby_type', User::class)->whereIn('addedby_id', $people))
            ->orWhere(fn ($query) => $query->where('addedby_type', Counsellor::class)->whereIn('addedby_id', $counsellors))
            ->orWhereIn('data->userId', $asJson($people))
            ->orWhereIn('data->counsellorId', $asJson($counsellors))
            // SCRUM-587 (M3): about a counsellor caring for them or a ward (Report::involves).
            ->orWhereIn('data->userId', $asJson(self::careCounsellorUserIds($viewer)))
            ->orWhereIn('data->counsellorId', $asJson(self::careCounsellorIds($viewer)))
            ->orWhere(fn ($query) => $query->where('reportable_type', HelpRequest::class)->whereIn('reportable_id', HelpRequest::query()->select('id')->where(fn ($query) => $query
                ->whereIn('user_id', $people)
                ->orWhereIn('counsellor_id', $counsellors)
                ->orWhereIn('pulled_counsellor_id', $counsellors)
                ->when($counsellors !== [], fn ($query) => $query->orWhere('status', HelpRequestStatusEnum::waiting->value)))))
            ->orWhere(fn ($query) => $query->where('reportable_type', Therapy::class)->whereIn('reportable_id', self::therapyIds($viewer)))
            ->orWhere(fn ($query) => $query->where('reportable_type', GroupTherapy::class)->whereIn('reportable_id', self::groupIds($viewer)))
            // A session's therapy or group -- or, when that one is gone (Report::therapy() is then null and
            // Report::involves() falls back to the session's addedby), sessions they or their counsellor profile added.
            ->orWhere(fn ($query) => $query->where('reportable_type', Session::class)->whereIn('reportable_id', Session::withTrashed()->select('id')->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('for_type', Therapy::class)->whereIn('for_id', self::therapyIds($viewer)))
                ->orWhere(fn ($query) => $query->where('for_type', GroupTherapy::class)->whereIn('for_id', self::groupIds($viewer)))
                ->orWhere(self::createdBy($viewer)))))
            ->orWhereNotIn('reportable_type', $known));
    }

    // The ids of every suspension $viewer is involved in (Suspension::involves()), exactly -- once a request.
    /** @return array<int, int> */
    public static function suspensionIds(User $viewer): array
    {
        return self::remember("suspensions:{$viewer->id}", fn () => Suspension::query()
            ->where(fn ($query) => $query->whereIn('user_id', [...self::people($viewer), ...self::careCounsellorUserIds($viewer)])->orWhereIn('report_id', self::reportIds($viewer)))
            ->with([
                'report.addedby' => fn ($morph) => $morph->morphWith([Counsellor::class => ['user']]),
                'report.reportable' => fn ($morph) => $morph->morphWith([Session::class => ['for'], HelpRequest::class => ['user']]),
            ])
            ->get()
            ->filter(fn (Suspension $suspension) => $suspension->involves($viewer))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all());
    }

    // Created by them, a ward, or one of their counsellor profiles (a therapy's or group's addedby).
    private static function createdBy(User $viewer): Closure
    {
        $people = self::people($viewer);
        $counsellors = self::counsellorIds($viewer);

        return fn ($query) => $query
            ->where(fn ($query) => $query->where('addedby_type', User::class)->whereIn('addedby_id', $people))
            ->orWhere(fn ($query) => $query->where('addedby_type', Counsellor::class)->whereIn('addedby_id', $counsellors));
    }

    // SCRUM-587: drop every memoised answer on the current request -- for tests that change who takes part between two
    // direct checks (an HTTP test gets a new request, and with it a clean memo, each call).
    public static function forgetAll(): void
    {
        $attributes = request()->attributes;
        foreach (array_keys($attributes->all()) as $key) {
            if (str_starts_with($key, 'admin_involvement.')) {
                $attributes->remove($key);
            }
        }
    }

    // Request-only memo: once per HTTP request (the request's own attributes, so the next request -- a test's next one
    // -- starts afresh). Not memoised in the console (queue workers, the scheduler, tinker): there is no request
    // boundary there, and a long-lived process must never reuse what it read for an earlier job.
    // Public for AdminAuthority (SCRUM-587), which memoises its answers the same way.
    public static function remember(string $key, Closure $compute): mixed
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return $compute();
        }

        $attributes = request()->attributes;
        $key = "admin_involvement.{$key}";

        if (! $attributes->has($key)) {
            $attributes->set($key, $compute());
        }

        return $attributes->get($key);
    }
}

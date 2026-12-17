<?php

namespace App\Support;

use App\Enums\HelpRequestStatusEnum;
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
    public static function people(User $viewer): array
    {
        return self::remember("people:{$viewer->id}", fn () => $viewer->wardIds()->map(fn ($id) => (int) $id)->push((int) $viewer->id)->unique()->values()->all());
    }

    /** @return array<int, int> */
    public static function counsellorIds(User $viewer): array
    {
        return self::remember("counsellors:{$viewer->id}", fn () => Counsellor::withTrashed()->whereIn('user_id', self::people($viewer))->pluck('id')->map(fn ($id) => (int) $id)->all());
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
            ->where(fn ($query) => $query->whereIn('user_id', self::people($viewer))->orWhereIn('report_id', self::reportIds($viewer)))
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

    // Request-only memo: once per HTTP request (the request's own attributes, so the next request -- a test's next one
    // -- starts afresh). Not memoised in the console (queue workers, the scheduler, tinker): there is no request
    // boundary there, and a long-lived process must never reuse what it read for an earlier job.
    private static function remember(string $key, Closure $compute): mixed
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

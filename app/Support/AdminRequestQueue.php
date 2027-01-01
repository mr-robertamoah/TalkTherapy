<?php

namespace App\Support;

use App\Enums\RequestTypeEnum;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\Request;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;

// SCRUM-387: the request types waiting on an administrator -- the admin area's "requests to resolve"
// queue, its counts and badges, and the only types an administrator may answer without being a
// party to them (EnsureUserCanRespondToRequestAction). Defined once here; everything else reads it.
//
// Each type:
// - `label`: the queue's name for one row of it;
// - `countKey`: its count in GetAdminToDoCountsAction (and badge, where it has one);
// - `countLabel`: the overview's name for that count;
// - `page`: the type's own page beside the queue (a route name and link text), or null;
// - `superOnly`: only super administrators see and answer it;
// - `whileNoGuardian`: it waits on an administrator only while its ward has no guardian who counts
//   (Request::wardHasGuardianWhileMinor() -- a dob change with one is the guardian's, whoever its `to`
//   names, SCRUM-610). Every other type here waits on them whoever its `to` is: the two
//   verification types are addressed to the first super administrator when created but every
//   administrator reviews them (the user's decision), and the rest never have a `to`.
final class AdminRequestQueue
{
    private const TYPES = [
        RequestTypeEnum::counsellor->value => [
            'label' => 'Counsellor verification',
            'countKey' => 'counsellorVerifications',
            'countLabel' => 'Counsellor verifications',
            'page' => ['route' => 'administrator.counsellor_verification', 'label' => 'Open counsellor verification'],
            'superOnly' => false,
            'whileNoGuardian' => false,
        ],
        RequestTypeEnum::organization->value => [
            'label' => 'Organisation verification',
            'countKey' => 'organizationVerifications',
            'countLabel' => 'Organisation verifications',
            // SCRUM-526: decided on the organisation's own admin page (legal name, registration number, admins).
            'page' => ['route' => 'administrator.organizations', 'label' => 'Open organisations'],
            'superOnly' => false,
            'whileNoGuardian' => false,
        ],
        RequestTypeEnum::ageVerification->value => [
            'label' => 'Age verification',
            'countKey' => 'ageVerifications',
            'countLabel' => 'Age verifications (not your own)',
            'page' => null,
            'superOnly' => false,
            'whileNoGuardian' => false,
        ],
        RequestTypeEnum::dobChange->value => [
            'label' => 'Date-of-birth change (no guardian)',
            'countKey' => 'dobChanges',
            'countLabel' => 'Date-of-birth changes with no guardian',
            'page' => null,
            'superOnly' => false,
            'whileNoGuardian' => true,
        ],
        RequestTypeEnum::refund->value => [
            'label' => 'Refund',
            'countKey' => 'refundRequests',
            'countLabel' => 'Refund requests',
            'page' => ['route' => 'administrator.refund_requests', 'label' => 'Open refund requests'],
            'superOnly' => false,
            'whileNoGuardian' => false,
        ],
        RequestTypeEnum::safeguardingException->value => [
            'label' => 'Safeguarding exception',
            'countKey' => 'safeguardingRequests',
            'countLabel' => 'Safeguarding requests',
            'page' => null,
            'superOnly' => true,
            'whileNoGuardian' => false,
        ],
    ];

    /** @return array<int, string> every queue type */
    public static function types(): array
    {
        return array_keys(self::inForce());
    }

    public static function includes(?string $type): bool
    {
        return ! is_null($type) && array_key_exists($type, self::inForce());
    }

    /** @return array<int, string> the types every administrator sees (no super-only ones) */
    public static function sharedTypes(): array
    {
        return array_keys(array_filter(self::inForce(), fn (array $type) => ! $type['superOnly']));
    }

    // SCRUM-600: the queue's types on this server -- an organisation's verification only while organisations are on.
    private static function inForce(): array
    {
        return array_filter(self::TYPES, fn (string $type) => ! OrganizationsFeature::hides($type), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<int, string> the types $viewer may see (none for a non-admin) */
    public static function typesFor(?User $viewer): array
    {
        if (! $viewer?->isAdmin()) {
            return [];
        }

        return $viewer->isSuperAdmin() ? self::types() : self::sharedTypes();
    }

    /** @return array<int, string> of $types, the ones that wait on an administrator only while the ward has no guardian */
    public static function whileNoGuardian(array $types): array
    {
        return array_values(array_filter($types, fn (string $type) => self::TYPES[$type]['whileNoGuardian'] ?? false));
    }

    public static function label(string $type): ?string
    {
        return self::TYPES[$type]['label'] ?? null;
    }

    public static function countKey(string $type): ?string
    {
        return self::TYPES[$type]['countKey'] ?? null;
    }

    public static function countLabel(string $type): ?string
    {
        return self::TYPES[$type]['countLabel'] ?? null;
    }

    /** @return ?array{route: string, label: string} */
    public static function page(string $type): ?array
    {
        return self::TYPES[$type]['page'] ?? null;
    }

    /** @return array<string, string> count key => type, for $types (default: every type) */
    public static function countKeys(?array $types = null): array
    {
        $types ??= self::types();

        return array_combine(
            array_map(fn (string $type) => self::TYPES[$type]['countKey'], $types),
            $types,
        );
    }

    /**
     * What the queue page needs to show each type it may list: its value, label and own page.
     *
     * @return array<int, array{value: string, label: string, page: ?array}>
     */
    public static function optionsFor(User $viewer): array
    {
        return array_map(
            fn (string $type) => ['value' => $type, 'label' => self::label($type), 'page' => self::page($type)],
            self::typesFor($viewer),
        );
    }

    // SCRUM-587 (M3 review, H1): whether $request waits on an administrator -- a queue type, and for a type that waits on
    // the ward's guardians first (a dob change), no guardian who counts (SCRUM-610: read live, not from `to`). The verification types wait on every
    // administrator whoever their `to` is (they are sent to the first super administrator), so an administrator answers
    // them only by the admin rule, never as their `to`.
    public static function waitsOnAdmin(Request $request): bool
    {
        if (! self::includes($request->type)) {
            return false;
        }

        return ! (self::whileNoGuardian([$request->type]) && $request->wardHasGuardianWhileMinor());
    }

    // SCRUM-587 (M3): of the requests $query would list, the ids $viewer sees only as "involved" (Request::involvesAdmin;
    // with $exceptOwn, not their own, which a list shows them in full). Found exactly, from an SQL superset: sent by or
    // about one of their parties (AdminInvolvement::isParty) or an organisation of theirs, or a refund (each refund's
    // payment is checked, its subject loaded with it). A list leaves these out of a search or a date range before paging
    // -- a row shown only as "involved" must not be found by what it hides.
    /** @return array<int, int> */
    public static function involvedIds(Builder $query, User $viewer, bool $exceptOwn = false): array
    {
        $users = AdminInvolvement::partyUserIds($viewer);
        $counsellors = AdminInvolvement::partyCounsellorIds($viewer) ?: [0];
        $party = fn (string $side) => fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where("requests.{$side}_type", User::class)->whereIn("requests.{$side}_id", $users))
            ->orWhere(fn (Builder $query) => $query->where("requests.{$side}_type", Counsellor::class)->whereIn("requests.{$side}_id", $counsellors));

        return (clone $query)
            ->reorder()
            ->withoutEagerLoads()
            ->where(fn (Builder $query) => $query
                ->where($party('from'))
                ->orWhere($party('for'))
                ->orWhere(fn (Builder $query) => $query->where('requests.for_type', Organization::class)->whereIn('requests.for_id', AdminInvolvement::organizationIds($viewer) ?: [0]))
                ->orWhere('requests.type', RequestTypeEnum::refund->value))
            ->with(['for' => fn (MorphTo $morph) => $morph->morphWith([Transaction::class => ['for']])])
            ->get(['requests.*'])
            ->filter(fn (Request $request) => $request->involvesAdmin($viewer) && ! ($exceptOwn && $request->isOwnRequestOf($viewer)))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }
}

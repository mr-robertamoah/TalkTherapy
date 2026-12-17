<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;
use InvalidArgumentException;

// SCRUM-554: one way to page and filter every admin list. A list reads its filters from the query string -- under a
// prefix when a page has several lists (`history_page`, `history_status`, ...; no prefix for a page's only list):
//   page    -- its own page (PER_PAGE rows)
//   name    -- the item's/person's name (AdminSearch's rules: MIN to MAX characters, matched literally by the caller);
//              only for a list with no search matching the same names (the search IS the name filter there)
//   from/to -- Y-m-d days in the app's timezone (UTC), inclusive: from the start of `from` to before the start of the
//              day after `to`; `to` is ignored when before `from`
//   search  -- the list's own search, only where it takes one (AdminSearch::term(): longer than MAX is refused, as on
//              every admin page)
//   options -- any allowlisted choice (status, type, role ...): ['status' => ['PENDING' => 'pending', ...]]
//   defaults -- SCRUM-555: an option's value when the URL has none (a queue that opens on its pending rows): it is in
//              force then, but not echoed in filters() (nothing to clear), and travels in toProp()'s `defaults` so the
//              page offers no separate "All" for it (an 'all' choice of the list's own does that, where it has one)
// A filter that can't be read (not a string, a bad date, a choice not on its list, a name too short or too long) is
// ignored, never an error -- the list is shown without it, and filters() (echoed back to the page) leaves it out.
//
// A page-wide parameter (e.g. one search over several lists) must not share a name with an unprefixed list's keys.
//
//   $list = AdminListFilters::fromRequest($request, 'history', statuses: CounsellorPayoutStatusEnum::values(), search: true);
//   $query->when($list->status, fn ($q, $status) => $q->where('status', $status));
//   $list->whereDateBetween($query, 'created_at');
//   return $list->toProp(SomeResource::collection($list->paginate($query))); // { data, links, meta, pageName, filters, defaults, options }
final class AdminListFilters
{
    public const PER_PAGE = 20;

    // SCRUM-555: a list's own "everything" choice, where its option has a default (the queues open on pending rows).
    public const ALL = 'all';

    // Dates outside these years are ignored (a typo like 0202-01-01 or 20260-01-01).
    public const MIN_YEAR = 2000;

    public const MAX_YEAR = 2100;

    // The fixed filters; an option can't take one of these names.
    private const RESERVED = ['page', 'name', 'from', 'to', 'search'];

    /**
     * @param  array<string, array<string, string>>  $options  each option's allowed values => labels
     * @param  array<string, string>  $chosen  each option's value in force
     */
    private function __construct(
        public readonly string $prefix,
        public readonly ?CarbonImmutable $from,
        public readonly ?CarbonImmutable $to,
        public readonly ?string $name,
        public readonly ?string $search,
        private readonly array $options,
        public readonly array $chosen,
        public readonly ?string $status,
        private readonly array $defaults = [],
    ) {}

    /**
     * @param  array<string, array<string, string>|array<int, string>>  $options  the choices this list may be filtered by,
     *                                                                            each value => label (or a list of values,
     *                                                                            shown in lower case)
     * @param  array<string, string>|array<int, string>  $statuses  shorthand for $options['status']
     * @param  bool  $search  whether this list takes its own search (`{prefix}_search`)
     * @param  array<string, string>  $defaults  SCRUM-555: an option's value when none (or a bad one) is asked for
     */
    public static function fromRequest(Request $request, string $prefix = '', array $options = [], array $statuses = [], bool $search = false, array $defaults = []): self
    {
        $read = fn (string $name) => self::text($request->query(self::key($prefix, $name)));

        if ($statuses !== []) {
            $options = ['status' => $statuses, ...$options];
        }
        $options = array_map(self::labelled(...), $options);
        if ($clash = array_intersect(array_keys($options), self::RESERVED)) {
            throw new InvalidArgumentException('An admin list option cannot be named '.implode(', ', $clash).'.');
        }

        $from = self::date($read('from'));
        $to = self::date($read('to'));
        if ($from && $to && $to->lt($from)) {
            $to = null;
        }

        $name = $read('name');
        $name = ! is_null($name) && mb_strlen($name) >= AdminSearch::MIN && mb_strlen($name) <= AdminSearch::MAX ? $name : null;

        $chosen = [];
        foreach ($options as $option => $choices) {
            $value = $read($option);
            if (! is_null($value) && array_key_exists($value, $choices)) {
                $chosen[$option] = $value;
            }
        }

        foreach ($defaults as $option => $value) {
            if (! array_key_exists($value, $options[$option] ?? [])) {
                throw new InvalidArgumentException("An admin list default must be one of its option's choices: {$option}.");
            }
            $chosen[$option] ??= $value;
        }

        return new self(
            $prefix,
            $from,
            $to,
            $name,
            $search ? AdminSearch::term($request, self::key($prefix, 'search')) : null,
            $options,
            $chosen,
            $chosen['status'] ?? null,
            $defaults,
        );
    }

    // SCRUM-555: an enum's cases as an option's choices, value => label -- the case's own label() where it has one (or
    // $label's), else its name in lower case.
    /**
     * @param  array<int, \BackedEnum>  $cases
     * @return array<string, string>
     */
    public static function enumOptions(array $cases, ?Closure $label = null): array
    {
        return collect($cases)->mapWithKeys(fn (\BackedEnum $case) => [(string) $case->value => match (true) {
            ! is_null($label) => $label($case),
            method_exists($case, 'label') => $case->label(),
            default => strtolower($case->name),
        }])->all();
    }

    // Whether an option is narrowing the list: set, and not its "all" choice.
    public function narrows(string $option): bool
    {
        $value = $this->option($option);

        return ! is_null($value) && $value !== self::ALL;
    }

    // A filter's query parameter: `name`, or `{prefix}_name`.
    public static function key(string $prefix, string $name): string
    {
        return $prefix === '' ? $name : "{$prefix}_{$name}";
    }

    public function pageName(): string
    {
        return self::key($this->prefix, 'page');
    }

    // The value in force of an option (status, type ...), or null.
    public function option(string $name): ?string
    {
        return $this->chosen[$name] ?? null;
    }

    // Narrows $query to rows whose $column falls on the days from..to: >= the start of `from`, < the start of the day
    // after `to` (no end-of-day rounding).
    public function whereDateBetween(Builder $query, string $column): Builder
    {
        return $query
            ->when($this->from, fn ($query, $from) => $query->where($column, '>=', $from))
            ->when($this->to, fn ($query, $to) => $query->where($column, '<', $to->addDay()));
    }

    // PER_PAGE rows of $query on this list's own page parameter; the links keep the whole query string (the other
    // lists' pages and filters too).
    public function paginate(Builder $query): LengthAwarePaginator
    {
        return $query->paginate(self::PER_PAGE, ['*'], $this->pageName())->withQueryString();
    }

    // The list as the page gets it: the paginator's { data, links, meta }, its page parameter (`pageName`: the page
    // takes only that from a link, merged into the current URL -- a list reloaded on its own keeps links built from an
    // older URL), the filters in force and the choices the page may offer ({ status: [{ value, label }] }). Takes a resource collection, or a paginator whose rows are already
    // arrays (->through(...)).
    public function toProp(AnonymousResourceCollection|LengthAwarePaginator $rows): array
    {
        $resource = $rows instanceof LengthAwarePaginator ? JsonResource::collection($rows) : $rows;

        return [
            ...$resource->response()->getData(true),
            'pageName' => $this->pageName(),
            'filters' => (object) $this->filters(),
            'defaults' => (object) $this->defaults,
            'options' => (object) array_map(
                fn (array $choices) => array_map(fn ($value, $label) => ['value' => (string) $value, 'label' => $label], array_keys($choices), $choices),
                $this->options,
            ),
        ];
    }

    // The filters in force, under their plain names (no prefix), only those set: { from, to, name, search, ...options }.
    // An option on its default is left out (it was not asked for).
    public function filters(): array
    {
        return array_filter([
            'from' => $this->from?->format('Y-m-d'),
            'to' => $this->to?->format('Y-m-d'),
            'name' => $this->name,
            'search' => $this->search,
            ...array_diff_assoc($this->chosen, $this->defaults),
        ], fn ($value) => ! is_null($value));
    }

    /**
     * @param  array<string, string>|array<int, string>  $choices
     * @return array<string, string>
     */
    private static function labelled(array $choices): array
    {
        if (! array_is_list($choices)) {
            return $choices;
        }

        return array_combine($choices, array_map(fn (string $value) => strtolower($value), $choices));
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    // A real Y-m-d day (2026-02-31 is not), from its start in the app's timezone.
    private static function date(?string $value): ?CarbonImmutable
    {
        if (is_null($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, config('app.timezone'));

        if (! $date || $date->format('Y-m-d') !== $value || $date->year < self::MIN_YEAR || $date->year > self::MAX_YEAR) {
            return null;
        }

        return $date;
    }
}

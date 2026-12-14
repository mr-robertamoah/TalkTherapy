<?php

namespace App\Support;

use App\Actions\Transaction\ResolveTransactionSubjectAction;
use App\Models\GroupTherapy;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;

// SCRUM-533: the ONE place that decides how a sponsoring organisation's reconciliation -- its page, its CSV export and
// a settled invoice's PDF -- refers to the members a row covers. Every row builder (OrganizationFinancedTransactionResource,
// OrganizationInvoiceResource, OrganizationInvoiceLineResource) calls this; the CSV and the PDF only ever copy what
// those resources produced, so nothing else words a member.
//
// A row covering several members never says how many (security review L2): in a small organisation, "1 member" on a
// month's invoice -- or a count that moves by one between months -- points at a person as surely as a name. An
// invoice's members are always "Members".
//
// SCRUM-535 (P7, the user's decision of 2026-12-12): a charge's or a line's member is "Member" unless ALL of:
// - they consented to be named to THIS organisation (organization_members.name_shared_with_org_at, the membership
//   between them and the organisation the row is billed to -- consent given to one organisation never names them to
//   another);
// - what was paid for isn't anonymous: not an anonymous therapy, not an anonymous group, and not a group they joined
//   anonymously (or have no membership row for -- unknown counts as anonymous);
// - their account still has a name (not anonymised or deleted).
// Then the row shows their display name (User::name -- first, last and other names), never a username or email.
// The listing actions call loadForCharges()/loadForInvoices() on the rows they return, so consents are read in a fixed
// number of queries per page, never per row, and read fresh on every request (withdrawing takes effect at once). A row
// that wasn't loaded this way is "Member": the default is never to name.
class OrganizationReconciliationMemberLabel
{
    // The member to name on a row, set by the loaders below (null: don't name them).
    private const NAMED = 'reconciliationNamedMember';

    // The one member a charge or an invoice line was for.
    public static function one(Model $row): ?string
    {
        $memberId = $row->getAttribute('user_id');

        if (is_null($memberId)) {
            return null;
        }

        $named = $row->relationLoaded(self::NAMED) ? $row->getRelation(self::NAMED) : null;

        return $named instanceof User && $named->id === (int) $memberId
            ? $named->name
            : __('organizations.reconciliation.member');
    }

    /**
     * The members an invoice's lines cover -- never names, never how many.
     *
     * @param  iterable<int, int|null>  $memberIds
     */
    public static function several(iterable $memberIds): ?string
    {
        return collect($memberIds)->filter()->isEmpty() ? null : __('organizations.reconciliation.members');
    }

    // Organisation-financed charges, with their subjects loaded (LoadTransactionSubjectsAction): each is billed to its
    // own organisation_id.
    public static function loadForCharges(Collection $transactions): void
    {
        $resolver = ResolveTransactionSubjectAction::new();

        self::load(
            $transactions,
            fn (Transaction $transaction) => $transaction->organization_id,
            fn (Transaction $transaction) => $resolver->forTransaction($transaction),
        );
    }

    // Retainer invoices with their lines (and the lines' sessions) loaded: each line is billed to its invoice's organisation.
    public static function loadForInvoices(Collection $invoices): void
    {
        $organizationOf = [];
        $lines = new Collection;

        foreach ($invoices as $invoice) {
            /** @var OrganizationInvoice $invoice */
            foreach ($invoice->relationLoaded('lines') ? $invoice->lines : [] as $line) {
                $organizationOf[$line->id] = $invoice->organization_id;
                $lines->push($line);
            }
        }

        self::load(
            $lines,
            fn (OrganizationInvoiceLine $line) => $organizationOf[$line->id] ?? null,
            fn (OrganizationInvoiceLine $line) => $line->session?->for,
            function (Collection $consenting) {
                $sessions = new Collection($consenting->pluck('session')->filter(fn ($session) => $session instanceof Session)->all());
                $withTrashed = fn ($query) => $query->withTrashed();
                $sessions->loadMissing(['for' => fn (MorphTo $morphTo) => $morphTo->constrain([
                    Therapy::class => $withTrashed,
                    GroupTherapy::class => $withTrashed,
                ])]);
            },
        );
    }

    /**
     * @param  Closure(Model): (int|null)  $organizationOf  the organisation the row is billed to
     * @param  Closure(Model): (Therapy|GroupTherapy|null)  $subjectOf  what the row paid for
     * @param  Closure(Collection): void|null  $prepare  loads what $subjectOf reads, for the consenting rows only
     */
    private static function load(Collection $rows, Closure $organizationOf, Closure $subjectOf, ?Closure $prepare = null): void
    {
        $rows->each(fn (Model $row) => $row->setRelation(self::NAMED, null));
        $rows = $rows->filter(fn (Model $row) => $row->getAttribute('user_id') && $organizationOf($row));

        if ($rows->isEmpty()) {
            return;
        }

        $key = fn (Model $row) => $organizationOf($row).':'.$row->getAttribute('user_id');
        $consents = OrganizationMember::query()
            ->whereIn('organization_id', $rows->map($organizationOf)->unique()->values())
            ->whereIn('user_id', $rows->pluck('user_id')->unique()->values())
            ->whereNotNull('name_shared_with_org_at')
            ->with('user')
            ->get()
            ->keyBy(fn (OrganizationMember $membership) => $membership->organization_id.':'.$membership->user_id);
        $consenting = $rows->filter(fn (Model $row) => $consents->has($key($row)))->values();

        if ($consenting->isEmpty()) {
            return;
        }

        if ($prepare) {
            $prepare($consenting);
        }

        $subjects = $consenting->map($subjectOf);
        $visibleInGroups = self::visibleGroupMemberships($consenting, $subjects);

        foreach ($consenting as $index => $row) {
            $memberId = (int) $row->getAttribute('user_id');
            $user = $consents->get($key($row))->user;

            if ($user && ! $user->anonymised_at && ! self::isAnonymous($subjects[$index], $memberId, $visibleInGroups)) {
                $row->setRelation(self::NAMED, $user);
            }
        }
    }

    // Anonymous unless it is known not to be: a therapy by its flag; a group by its flag and the member's own row's.
    private static function isAnonymous(Therapy|GroupTherapy|null $subject, int $memberId, array $visibleInGroups): bool
    {
        return match (true) {
            $subject instanceof Therapy => (bool) $subject->anonymous,
            $subject instanceof GroupTherapy => (bool) $subject->anonymous || ! isset($visibleInGroups[$subject->id.':'.$memberId]),
            default => true,
        };
    }

    // "group:user" for each of these groups' membership rows that isn't anonymous -- one query for the whole page.
    private static function visibleGroupMemberships(Collection $rows, BaseCollection $subjects): array
    {
        $groupIds = $subjects->filter(fn ($subject) => $subject instanceof GroupTherapy)->pluck('id')->unique()->values();

        if ($groupIds->isEmpty()) {
            return [];
        }

        return DB::table('group_therapy_user')
            ->whereIn('group_therapy_id', $groupIds)
            ->whereIn('user_id', $rows->pluck('user_id')->unique()->values())
            ->where('anonymous', false)
            ->get(['group_therapy_id', 'user_id'])
            ->mapWithKeys(fn ($membership) => [$membership->group_therapy_id.':'.$membership->user_id => true])
            ->all();
    }
}

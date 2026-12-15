<?php

namespace App\Support;

use App\Actions\Transaction\LoadTransactionSubjectsAction;
use App\Actions\Transaction\ResolveTransactionSubjectAction;
use App\Models\GroupTherapy;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use WeakMap;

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
// - they weren't anonymous in what was paid for, then or now: the row's snapshot (member_anonymous, written with the
//   row) and the live rule (isAnonymousIn()) must both say so -- an anonymous therapy, an anonymous group, or a group
//   they joined anonymously (or have no membership row for: unknown counts as anonymous);
// - their account is an adult's and still has a name (not a minor, not anonymised, not deleted).
// Then the row shows their display name (User::name: first, last and other names) -- never a username or email.
//
// The listing actions call loadForCharges()/loadForInvoices() on the rows they return: consents are read in a fixed
// number of queries per page, never per row, and fresh on every request (withdrawing takes effect at once). The name
// is kept beside the row in a WeakMap -- never on the model, so nothing about the member can be serialised with it --
// and a row that wasn't loaded this way is "Member": the default is never to name.
class OrganizationReconciliationMemberLabel
{
    /** @var WeakMap<Model, string>|null the display name to show for a loaded row */
    private static ?WeakMap $names = null;

    // The one member a charge or an invoice line was for.
    public static function one(Model $row): ?string
    {
        if (is_null($row->getAttribute('user_id'))) {
            return null;
        }

        return self::names()[$row] ?? __('organizations.reconciliation.member');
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

    // Whether $member is anonymous in $subject as things stand: an anonymous therapy; an anonymous group, or one whose
    // membership row for them is anonymous or missing; anything else unknown. Also how ChargeOrganizationForModelAction
    // and RecordOrganizationInvoiceLineForSessionAction snapshot member_anonymous when they write a row.
    public static function isAnonymousIn(Therapy|GroupTherapy|null $subject, User $member): bool
    {
        return match (true) {
            $subject instanceof Therapy => (bool) $subject->anonymous,
            $subject instanceof GroupTherapy => (bool) $subject->anonymous || (bool) ($subject->membershipOf($member)?->anonymous ?? true),
            default => true,
        };
    }

    // Organisation-financed charges: each is billed to its own organization_id.
    public static function loadForCharges(Collection $transactions): void
    {
        LoadTransactionSubjectsAction::new()->execute($transactions);
        $resolver = ResolveTransactionSubjectAction::new();

        self::name($transactions->map(fn (Transaction $transaction) => [
            $transaction, $transaction->organization_id, $resolver->forTransaction($transaction),
        ])->all());
    }

    // Retainer invoices with their lines loaded: each line is billed to its invoice's organisation.
    public static function loadForInvoices(Collection $invoices): void
    {
        $lines = $invoices->flatMap(fn (OrganizationInvoice $invoice) => $invoice->relationLoaded('lines')
            ? $invoice->lines->map(fn (OrganizationInvoiceLine $line) => [$line, $invoice->organization_id])
            : []);

        // A line's session (and its therapy or group) -- loaded only if the session itself was.
        LoadTransactionSubjectsAction::new()->loadSessionParents(
            $lines->map(fn (array $entry) => $entry[0]->relationLoaded('session') ? $entry[0]->session : null)
        );

        self::name($lines->map(fn (array $entry) => [
            ...$entry, $entry[0]->relationLoaded('session') ? $entry[0]->session?->for : null,
        ])->all());
    }

    /**
     * The naming pass: which of these rows to name, and with what.
     *
     * Each entry: [the row, the organisation it's billed to, what it paid for].
     *
     * @param  array<int, array{0: Model, 1: int|null, 2: Therapy|GroupTherapy|null}>  $entries
     */
    private static function name(array $entries): void
    {
        $names = self::names();
        $candidates = [];

        foreach ($entries as $entry) {
            [$row, $organizationId] = $entry;
            unset($names[$row]);

            // Never named if it was anonymous when written (or written before the snapshot existed).
            if ($row->getAttribute('user_id') && $organizationId && $row->getAttribute('member_anonymous') === false) {
                $candidates[] = $entry;
            }
        }

        if ($candidates === []) {
            return;
        }

        $key = fn (int $organizationId, int $memberId) => $organizationId.':'.$memberId;
        $consents = OrganizationMember::query()
            ->whereIn('organization_id', array_unique(array_map(fn (array $entry) => $entry[1], $candidates)))
            ->whereIn('user_id', array_unique(array_map(fn (array $entry) => $entry[0]->getAttribute('user_id'), $candidates)))
            ->whereNotNull('name_shared_with_org_at')
            // Only what the name and the adult check read.
            ->with('user:id,firstName,lastName,otherNames,dob,anonymised_at')
            ->get(['id', 'organization_id', 'user_id'])
            ->keyBy(fn (OrganizationMember $membership) => $key($membership->organization_id, $membership->user_id));

        $consenting = array_filter($candidates, fn (array $entry) => $consents->has($key($entry[1], $entry[0]->getAttribute('user_id'))));
        $subjects = array_map(fn (array $entry) => $entry[2], $consenting);
        $visibleInGroups = self::visibleGroupMemberships($consenting, $subjects);

        foreach ($consenting as $index => [$row, $organizationId]) {
            $memberId = (int) $row->getAttribute('user_id');
            $user = $consents->get($key($organizationId, $memberId))->user;
            $subject = $subjects[$index];
            $anonymous = match (true) {
                $subject instanceof Therapy => (bool) $subject->anonymous,
                $subject instanceof GroupTherapy => (bool) $subject->anonymous || ! isset($visibleInGroups[$subject->id.':'.$memberId]),
                default => true,
            };

            if ($user && ! $user->anonymised_at && $user->isAdult() && ! $anonymous) {
                $names[$row] = $user->name;
            }
        }
    }

    // "group:user" for each of these groups' membership rows that isn't anonymous -- one query for the whole page (the
    // batched form of isAnonymousIn()'s group rule).
    private static function visibleGroupMemberships(array $entries, array $subjects): array
    {
        $groupIds = collect($subjects)->filter(fn ($subject) => $subject instanceof GroupTherapy)->pluck('id')->unique()->values();

        if ($groupIds->isEmpty()) {
            return [];
        }

        return DB::table('group_therapy_user')
            ->whereIn('group_therapy_id', $groupIds)
            ->whereIn('user_id', array_unique(array_map(fn (array $entry) => $entry[0]->getAttribute('user_id'), $entries)))
            ->whereNull('left_at')
            ->where('anonymous', false)
            ->get(['group_therapy_id', 'user_id'])
            ->mapWithKeys(fn ($membership) => [$membership->group_therapy_id.':'.$membership->user_id => true])
            ->all();
    }

    private static function names(): WeakMap
    {
        return self::$names ??= new WeakMap;
    }
}

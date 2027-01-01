<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Models\GroupTherapy;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\Session;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// SCRUM-596: retainer invoice lines for group therapy that were billed wrongly before RecordOrganizationInvoiceLineForSession
// Action was fixed, for organizations:report-group-overbilling. A line is over-billed, first reason that applies:
//  - FREE_GROUP: the group isn't paid (never billable; the old code already skipped these -- listed for completeness);
//  - FREE_SESSION: a FREE session of a paid group;
//  - GROUPS_NOT_INCLUDED: the member's billing config, as it stood when the line was recorded (includedGroupsAt()), had
//    include_group_therapies off. A line with no such config on record (the membership is gone) can't be judged and
//    isn't listed;
//  - PER_THERAPY_REPEAT: a group paid for once per therapy, billed again. Of the lines not listed above, a member's lines
//    on one session in the group stay -- the earliest session with a line on a SETTLED invoice (already paid, so the one
//    to keep), otherwise the earliest session billed -- and every line of their other sessions is a repeat.
//  - RETAINER_COVERS_NO_GROUPS (SCRUM-616): every other retainer line for a group session. A retainer no longer covers
//    group places at all (RecordOrganizationInvoiceLineForSessionAction writes none now), so each line left is one the
//    organisation wouldn't be billed for today. It was right under the rule of its time: a SETTLED one needs no credit
//    (the command says so); an unsettled one is removed by --fix like the others (no real money had moved on any server
//    when the rule changed -- the production checklist says what ops do with a real one).
// Fixable: the line's invoice hasn't been claimed for settlement (OPEN) or its settlement failed (FAILED -- a retry works
// the amount out from its lines again). A PENDING invoice is being settled now (run again once it resolves); a SETTLED
// one was paid, so its lines are listed for a manual credit.
class FindOverBilledGroupInvoiceLinesAction extends Action
{
    public const FREE_GROUP = 'free_group';

    public const FREE_SESSION = 'free_session';

    public const GROUPS_NOT_INCLUDED = 'groups_not_included';

    public const PER_THERAPY_REPEAT = 'per_therapy_repeat';

    public const RETAINER_COVERS_NO_GROUPS = 'retainer_covers_no_groups';

    public const FIXABLE_STATUSES = [OrganizationInvoiceStatusEnum::open->value, OrganizationInvoiceStatusEnum::failed->value];

    // What fix() did.
    public const REMOVED = 'removed';

    public const REMOVED_WITH_INVOICE = 'removed_with_invoice';

    public const REMOVED_INVOICE_KEPT = 'removed_invoice_kept';

    // The line went; its invoice, now empty, stays: its period hasn't ended, or it is a simulated invoice opened while
    // payments were simulated. Settlement skips an empty invoice.
    public const REMOVED_INVOICE_LEFT_EMPTY = 'removed_invoice_left_empty';

    public const NOT_REMOVED = 'not_removed';

    private const CHUNK = 500;

    /**
     * @return Collection<int, array{line: OrganizationInvoiceLine, reason: string, fixable: bool}>
     */
    public function execute(): Collection
    {
        $found = collect();
        $perTherapy = collect();

        OrganizationInvoiceLine::query()
            ->whereIn('session_id', Session::withTrashed()->select('id')->where('for_type', GroupTherapy::class))
            ->with([
                'organizationInvoice',
                'session' => fn ($query) => $query->withTrashed()->with(['for' => fn ($query) => $query->withTrashed()]),
            ])
            ->chunkById(self::CHUNK, function (Collection $lines) use ($found, $perTherapy) {
                $includesGroups = self::includedGroupsAt($lines);

                foreach ($lines as $line) {
                    $group = $line->session?->for;

                    if (! $group instanceof GroupTherapy) {
                        continue;
                    }

                    $reason = match (true) {
                        $group->payment_type !== TherapyPaymentTypeEnum::paid->value => self::FREE_GROUP,
                        $line->session->payment_type === TherapyPaymentTypeEnum::free->value => self::FREE_SESSION,
                        ($includesGroups[$line->id] ?? null) === false => self::GROUPS_NOT_INCLUDED,
                        default => null,
                    };

                    if ($reason) {
                        $found->push($this->row($line, $reason));
                    } elseif (data_get($group->payment_data, 'per') === TherapyPerPaymentEnum::therapy->value) {
                        $perTherapy->push($line);
                    } else {
                        $found->push($this->row($line, self::RETAINER_COVERS_NO_GROUPS));
                    }
                }
            });

        $perTherapy->groupBy(fn (OrganizationInvoiceLine $line) => $line->session->for_id.':'.$line->user_id)
            ->each(function (Collection $memberLines) use ($found) {
                $sorted = $memberLines->sortBy('id');
                $kept = ($sorted->first(fn (OrganizationInvoiceLine $line) => $line->organizationInvoice?->status === OrganizationInvoiceStatusEnum::settled->value)
                    ?? $sorted->first())->session_id;

                $sorted->each(fn (OrganizationInvoiceLine $line) => $found->push($this->row(
                    $line,
                    $line->session_id === $kept ? self::RETAINER_COVERS_NO_GROUPS : self::PER_THERAPY_REPEAT,
                )));
            });

        return $found->sortBy(fn (array $row) => $row['line']->id)->values();
    }

    // Removes $line if its invoice is still unsettled (OPEN or FAILED) -- re-checked under the invoice's row lock, the one
    // a settlement's claim takes -- and nothing was earned from it. An invoice left with no lines goes too, in the same
    // transaction, only when all of these hold: its period has ended (period_end before today, settlement's own rule --
    // so no held session can still be adding a line to it), it wasn't opened while payments were simulated (deleting that
    // one would make the rest of its month billable for real), a locking read under the invoice's lock finds no line,
    // and no settlement payment was recorded against it (kept as history). Otherwise it stays, empty; settlement skips
    // empty invoices.
    public function fix(OrganizationInvoiceLine $line): string
    {
        return DB::transaction(function () use ($line) {
            $invoice = OrganizationInvoice::query()->whereKey($line->organization_invoice_id)->lockForUpdate()->first();

            if (! $invoice || ! in_array($invoice->status, self::FIXABLE_STATUSES, true)
                || DB::table('counsellor_earnings')->where('organization_invoice_line_id', $line->id)->exists()
                || ! OrganizationInvoiceLine::query()->whereKey($line->id)->delete()) {
                return self::NOT_REMOVED;
            }

            if ($invoice->lines()->lockForUpdate()->exists()) {
                return self::REMOVED;
            }

            if ($invoice->period_end->greaterThanOrEqualTo(today()) || $invoice->opened_while_simulated) {
                return self::REMOVED_INVOICE_LEFT_EMPTY;
            }

            if (Transaction::query()->where('for_type', OrganizationInvoice::class)->where('for_id', $invoice->id)->exists()) {
                return self::REMOVED_INVOICE_KEPT;
            }

            $invoice->delete();

            return self::REMOVED_WITH_INVOICE;
        });
    }

    // Line id => whether the member's billing config with the line's organisation included group therapy when the line
    // was recorded (the config in effect at the line's created_at: the latest effective_from at or before it); no entry
    // when no config was in effect then (or the membership is gone). Each line's organizationInvoice is read (loaded if
    // missing).
    /** @return array<int, bool> */
    public static function includedGroupsAt(Collection $lines): array
    {
        if ($lines->isEmpty()) {
            return [];
        }

        $lines->loadMissing('organizationInvoice');

        $members = OrganizationMember::query()
            ->whereIn('user_id', $lines->pluck('user_id')->filter()->unique())
            ->whereIn('organization_id', $lines->pluck('organizationInvoice.organization_id')->filter()->unique())
            ->with(['billingConfigs' => fn ($query) => $query->orderBy('effective_from')->orderBy('id')])
            ->get()
            ->keyBy(fn (OrganizationMember $member) => $member->organization_id.':'.$member->user_id);

        $answers = [];

        foreach ($lines as $line) {
            $configs = $members->get($line->organizationInvoice?->organization_id.':'.$line->user_id)?->billingConfigs;
            $config = $configs?->filter(fn (OrganizationMemberBillingConfig $config) => $config->effective_from->lte($line->created_at))->last();

            if ($config) {
                $answers[$line->id] = (bool) $config->include_group_therapies;
            }
        }

        return $answers;
    }

    private function row(OrganizationInvoiceLine $line, string $reason): array
    {
        return [
            'line' => $line,
            'reason' => $reason,
            'fixable' => in_array($line->organizationInvoice?->status, self::FIXABLE_STATUSES, true),
        ];
    }
}

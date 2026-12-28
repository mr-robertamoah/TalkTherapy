<?php

namespace App\DTOs;

use App\Models\Counsellor;
use App\Models\User;
use Carbon\CarbonInterface;
use MrRobertAmoah\DTO\BaseDTO;

// SCRUM-529: who is looking, whose rows, and the filters every payment-history view takes. Amounts are always minor
// units with their currency; `from`/`to` are inclusive calendar days (Y-m-d) on the row's created_at.
//
// For the controllers that come later (P2/P4/P5/P6): build this with fromArray() from FormRequest-validated input only,
// set `user` server-side from the signed-in user, and never take `counsellor` (or `user`) from input -- the actions
// check access against them, so a client-supplied one would be the viewer vouching for themselves. `subject` may come
// from input (a guardian naming a ward): the action checks it.
class PaymentHistoryDTO extends BaseDTO
{
    // The viewer -- every action checks this person may see the rows asked for.
    public ?User $user = null;

    // Client history: whose payments (the viewer, or a ward of theirs). Defaults to the viewer.
    public ?User $subject = null;

    // Counsellor history: whose earnings/payouts. Defaults to the viewer's own counsellor profile.
    public ?Counsellor $counsellor = null;

    // Counsellor history: `earnings` (default) or `payouts`.
    public ?string $kind = null;

    // SCRUM-532: counsellor earnings only -- just those claimed by this payout (always within the counsellor's own).
    public ?int $payoutId = null;

    public CarbonInterface|string|null $from = null;

    public CarbonInterface|string|null $to = null;

    public ?string $status = null;

    // SCRUM-533: several statuses at once (the organisation reconciliation page's status codes, each covering one or
    // more of a list's own statuses -- OrganizationReconciliationStatusEnum). An empty array matches nothing.
    public ?array $statuses = null;

    // SCRUM-533: organisation ledger only -- just the rows involving this counsellor. A filter on rows the viewer may
    // already see (the organisation's own), never an access check, so it may come from validated input.
    public ?int $counsellorId = null;

    public ?string $currency = null;

    // SCRUM-566 (SCRUM-561): organisation ledger only -- just the simulated rows (true), just the real ones (false), or
    // both (null). The reconciliation page lists, totals and exports each on its own.
    public ?bool $simulated = null;

    public ?int $perPage = null;

    public ?int $page = null;
}

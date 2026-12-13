<?php

namespace App\DTOs;

use App\Models\Counsellor;
use App\Models\User;
use Carbon\CarbonInterface;
use MrRobertAmoah\DTO\BaseDTO;

// SCRUM-529: who is looking, whose rows, and the filters every payment-history view takes. Amounts are always minor
// units with their currency; `from`/`to` are inclusive calendar days on the row's created_at.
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

    public CarbonInterface|string|null $from = null;

    public CarbonInterface|string|null $to = null;

    public ?string $status = null;

    public ?string $currency = null;

    public ?int $perPage = null;

    public ?int $page = null;
}

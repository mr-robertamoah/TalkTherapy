<?php

namespace App\Actions\Guardianship;

use App\Actions\Action;
use App\Models\GuardianPaymentAsk;
use Illuminate\Support\Facades\Log;

// SCRUM-624 (SCRUM-593 M6): a ward's asks of their guardians to pay only matter for a day (the "Asked your guardian" state
// and the daily limits -- AskGuardiansToPayAction), so they are deleted a week after the last one for that place. Daily.
class PruneGuardianPaymentAsksAction extends Action
{
    public const KEEP_DAYS = 7;

    public function execute(): int
    {
        $deleted = GuardianPaymentAsk::query()->where('asked_at', '<', now()->subDays(self::KEEP_DAYS))->delete();

        if ($deleted) {
            Log::info('Guardian payment asks pruned.', ['deleted' => $deleted]);
        }

        return $deleted;
    }
}

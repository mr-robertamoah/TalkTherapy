<?php

namespace App\Actions\Guardianship;

use App\Actions\Action;
use App\Models\GuardianPaymentAsk;
use App\Models\User;

// SCRUM-624 (SCRUM-593 M6): what the ward's "Ask a guardian to pay" button needs (the `guardianPayAsk` page prop on the
// therapy and group pages, and on the home page's payment-required banner): null when the viewer can't ask anyone -- an
// adult, a minor with no guardian that counts (a suspended guardian doesn't), or one whose own account is suspended --
// otherwise the places they asked for in the last AskGuardiansToPayAction::ASK_AGAIN_AFTER_HOURS, as the pay cards' keys
// ("therapy-5", "session-9"), so the button reads "Asked your guardian" across reloads. Whether a guardian could pay for
// one place is only checked when they ask (AskGuardiansToPayAction); the page shows the button beside the ward's own pay
// button.
class GetGuardianPaymentAskStateAction extends Action
{
    public function execute(?User $viewer): ?array
    {
        if (! $viewer || $viewer->isAdult() || $viewer->activeSuspension() || ! $viewer->hasActiveGuardian()) {
            return null;
        }

        return [
            'asked' => GuardianPaymentAsk::query()
                ->where('ward_id', $viewer->id)
                ->where('asked_at', '>', now()->subHours(AskGuardiansToPayAction::ASK_AGAIN_AFTER_HOURS))
                ->get(['payable_type', 'payable_id'])
                ->map(fn (GuardianPaymentAsk $ask) => $ask->payable_type.'-'.$ask->payable_id)
                ->values()
                ->all(),
        ];
    }
}

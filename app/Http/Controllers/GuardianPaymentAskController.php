<?php

namespace App\Http\Controllers;

use App\Actions\Guardianship\AskGuardiansToPayAction;
use App\Http\Requests\AskGuardianToPayRequest;
use Illuminate\Http\JsonResponse;

// SCRUM-624 (SCRUM-593 M6): the ward's "Ask a guardian to pay" (AskGuardiansToPayAction). Asking again within the day
// isn't an error: it answers `sent: false` and says they were asked recently. Refusals are the app's own (422/403).
class GuardianPaymentAskController extends Controller
{
    public function __invoke(AskGuardianToPayRequest $request): JsonResponse
    {
        $sent = AskGuardiansToPayAction::new()->execute($request->user(), $request->payable());

        return response()->json([
            'sent' => $sent,
            'message' => __($sent ? 'guardian.pay.ask.sent' : 'guardian.pay.ask.already_asked'),
        ]);
    }
}

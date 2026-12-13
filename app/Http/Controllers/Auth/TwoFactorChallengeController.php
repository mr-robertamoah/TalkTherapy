<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\CompleteLoginAction;
use App\Actions\TwoFactor\CancelTwoFactorResetAction;
use App\Actions\TwoFactor\VerifyTwoFactorCodeAction;
use App\Exceptions\TwoFactorException;
use App\Http\Controllers\Controller;
use App\Models\TwoFactorReset;
use App\Notifications\TwoFactorChangedNotification;
use App\Support\SignInDestination;
use App\Support\TwoFactorLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

// SCRUM-34b: the second step of signing in -- a code from the authenticator app, or a recovery code. Only reachable
// after the right password, for 5 minutes; otherwise back to the sign-in page.
class TwoFactorChallengeController extends Controller
{
    public function create(Request $request): Response|RedirectResponse
    {
        if (! TwoFactorLogin::user($request)) {
            return $this->restart($request);
        }

        return Inertia::render('Auth/TwoFactorChallenge');
    }

    public function store(Request $request): RedirectResponse
    {
        $user = TwoFactorLogin::user($request);

        if (! $user) {
            return $this->restart($request);
        }

        $validated = $request->validate(['code' => ['required', 'string', 'max:20']]);

        try {
            $used = VerifyTwoFactorCodeAction::new()->execute($user, $validated['code']);
        } catch (TwoFactorException $exception) {
            throw ValidationException::withMessages(['code' => $exception->getMessage()]);
        }

        if (! $used) {
            throw ValidationException::withMessages(['code' => 'That code didn\'t work. Try the newest code from your app, or a recovery code.']);
        }

        $remember = TwoFactorLogin::remember($request);
        TwoFactorLogin::forget($request);
        CompleteLoginAction::new()->execute($request, $user, $remember);

        // SCRUM-424: signing in with a code (or a recovery code) shows they still have it -- a reset the team scheduled
        // is cancelled, and they're told.
        CancelTwoFactorResetAction::new()->forUser($user, TwoFactorReset::CANCELLED_BY_SIGN_IN, $user);

        // A recovery code is a lost-phone route: the person hears of it, so a stolen code can't be used unseen.
        if ($used === VerifyTwoFactorCodeAction::RECOVERY) {
            $user->notify(new TwoFactorChangedNotification(TwoFactorChangedNotification::RECOVERY_CODE_USED));
        }

        // SCRUM-518: as BeginSignInAction -- a verified counsellor lands on their dashboard.
        return redirect()->intended(SignInDestination::for($user));
    }

    private function restart(Request $request): RedirectResponse
    {
        TwoFactorLogin::forget($request);

        return redirect()->route('login')->with('status', 'Please sign in again.');
    }
}

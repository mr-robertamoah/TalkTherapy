<?php

namespace App\Http\Controllers\Auth;

use App\Actions\AccountSetup\SendAccountInviteAction;
use App\Actions\Auth\SetNewPasswordAction;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\PasswordRules;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

// SCRUM-574 (SCRUM-573): the link in an account invite (AccountInviteNotification) -- the person a super administrator
// created an account for chooses its password, which also verifies their email (the link reached it). Through the
// `invites` broker (7 days), apart from password resets. Only for an account with no password yet: one that has one
// signs in (or resets it) instead. The account is never signed in from here -- they sign in with the new password, so
// every sign-in rule (two-factor included) applies.
class AcceptInviteController extends Controller
{
    // The messages' keys (lang/{locale}/auth_pages.php), worded in the visitor's language.
    public const INVALID = 'auth_pages.accept_invite.invalid';

    public const ALREADY_SET_UP = 'auth_pages.accept_invite.already_set_up';

    public const DONE = 'auth_pages.accept_invite.done';

    // Security review: the token is in this page's URL, so it is never sent on as a referrer (as the email-change links).
    public function create(Request $request, string $token): SymfonyResponse
    {
        $email = (string) $request->query('email', '');
        $user = $this->accountFor($email, $token);

        return Inertia::render('Auth/AcceptInvite', [
            'email' => $email,
            'token' => $token,
            // Only once the link is known to be good, so nobody without one learns anything about an account.
            'problem' => match (true) {
                ! $user => __(self::INVALID),
                $user->hasPassword() => __(self::ALREADY_SET_UP),
                default => null,
            },
        ])->toResponse($request)->withHeaders(['Referrer-Policy' => 'no-referrer']);
    }

    /**
     * @throws ValidationException
     */
    public function store(Request $request, string $token): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => PasswordRules::for(),
        ]);

        $status = $this->broker()->reset(
            [...$request->only('email', 'password', 'password_confirmation'), 'token' => $token],
            function (User $user) use ($request) {
                // The token is good, so this says nothing to someone without one. The token stays usable.
                if ($user->hasPassword()) {
                    throw ValidationException::withMessages(['email' => __(self::ALREADY_SET_UP)]);
                }

                SetNewPasswordAction::new()->execute($user, $request->password, verifyEmail: true);
            }
        );

        if ($status !== PasswordBroker::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => __(self::INVALID)]);
        }

        return redirect()->route('login')->with('status', __(self::DONE));
    }

    private function accountFor(string $email, string $token): ?User
    {
        $user = $email !== '' ? $this->broker()->getUser(['email' => $email]) : null;

        return $user instanceof User && $this->broker()->tokenExists($user, $token) ? $user : null;
    }

    private function broker(): PasswordBroker
    {
        return SendAccountInviteAction::broker();
    }
}

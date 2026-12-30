<?php

namespace App\Actions\Auth;

use App\Actions\Action;
use App\Models\User;
use App\Rules\PasswordDoesNotContainIdentity;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// SCRUM-574 (SCRUM-573 refactor): setting a new password through an emailed token -- the password reset
// (NewPasswordController) and an administrator's account invite (AcceptInviteController). Called once the token is
// known to be good, from the password broker's callback: the form has already met the policy (PasswordRules::for()),
// so only the part that needs the account (its username, SCRUM-35) is checked here -- a refusal leaves the token usable.
// $verifyEmail: the invite's -- the link reached the account's address, so it is verified in the same save.
class SetNewPasswordAction extends Action
{
    /**
     * @throws ValidationException
     */
    public function execute(User $user, string $password, bool $verifyEmail = false): void
    {
        Validator::make(['password' => $password], ['password' => [new PasswordDoesNotContainIdentity($user)]])->validate();

        $user->forceFill([
            'password' => Hash::make($password),
            // SCRUM-35b: it has just met the whole policy, the breached-list check included.
            'password_weak_reason' => null,
            'password_checked_at' => config('auth.password_policy.uncompromised') ? now() : null,
            'remember_token' => Str::random(60),
            ...($verifyEmail && ! $user->hasVerifiedEmail() ? ['email_verified_at' => now()] : []),
        ])->save();

        // SCRUM-574 (security review): a password set any way (a reset too) ends an administrator's invite still waiting,
        // so its link can't be used afterwards.
        if (filled($user->email)) {
            DB::table((string) config('auth.passwords.invites.table'))->where('email', $user->email)->delete();
        }

        event(new PasswordReset($user));
    }
}

<?php

namespace App\Support;

use App\Models\User;
use App\Providers\RouteServiceProvider;

// SCRUM-518: where signing in lands when there is no intended URL -- a currently verified counsellor on their own
// dashboard, everyone else (an unverified, lapsed or revoked counsellor included) on the home page, as before. Callers
// pass it to redirect()->intended(), so a link opened while signed out still wins.
class SignInDestination
{
    public static function for(User $user): string
    {
        return $user->counsellor?->isVerified()
            ? route('counsellor.dashboard', absolute: false)
            : RouteServiceProvider::HOME;
    }
}

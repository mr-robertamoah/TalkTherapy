<?php

namespace App\Http\Controllers;

use App\Actions\Recording\ListSessionRecordingsAction;
use App\Actions\Suspension\SubmitSuspensionAppealAction;
use App\Enums\SuspensionScopeEnum;
use App\Models\Suspension;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

// SCRUM-359: the suspended person's own page -- what the suspension covers, until when, the reason
// written for them, and their one appeal. Reachable while the account is suspended.
class SuspensionController extends Controller
{
    public function show(Request $request)
    {
        $suspension = $request->user()->anyActiveSuspension();

        if (! $suspension) {
            return Redirect::route('home');
        }

        // SCRUM-493 (the user's decision D2): a suspended account can still delete the session recordings it is in -- the
        // "What we hold about you" list, here, since the rest of the app (that page included) stays closed to it. Never
        // playable from here: playback stays blocked while suspended.
        $recordings = $suspension->scope === SuspensionScopeEnum::account
            ? collect(ListSessionRecordingsAction::new()->forPerson($request->user())['items'])->map(fn (array $item) => [...$item, 'canPlay' => false])->all()
            : [];

        return Inertia::render('Suspended', [
            'suspension' => $suspension->presentForPerson(),
            'recordings' => $recordings,
        ]);
    }

    public function appeal(Request $request, int $suspension)
    {
        try {
            $validated = $request->validate(['appeal' => ['required', 'string', 'max:3000']]);

            SubmitSuspensionAppealAction::new()->execute($request->user(), Suspension::find($suspension), $validated['appeal']);

            return Redirect::back()->with('message', 'Your appeal has been sent. You will be emailed the decision.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $th) {
            return Redirect::back()->withErrors(['appeal' => $this->messageFor($th, $this->statusFor($th))]);
        }
    }
}

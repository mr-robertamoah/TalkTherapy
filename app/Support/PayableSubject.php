<?php

namespace App\Support;

use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use Illuminate\Http\Request;

// SCRUM-624 (SCRUM-593 M6): the one mapping between what a person pays for -- a 1:1 therapy, a group place or a session
// -- and its subject name ('therapy', 'group_therapy', 'session'): the Guardian Hub's pay cards (WardPayableResource),
// the asks a ward makes of their guardians (GuardianPaymentAsk) and their notice. And the one way a payable is read from
// a route (transactions.initiate.* and *.guardian_payment.ask).
final class PayableSubject
{
    public const CLASSES = [
        'therapy' => Therapy::class,
        'group_therapy' => GroupTherapy::class,
        'session' => Session::class,
    ];

    public static function of(Therapy|GroupTherapy|Session $payable): string
    {
        return array_search($payable::class, self::CLASSES, true);
    }

    // The payable a saved subject and id name, or null (an unknown subject, a non-numeric id, or nothing with that id).
    public static function find(mixed $subject, mixed $id): Therapy|GroupTherapy|Session|null
    {
        if (! is_string($subject) || ! isset(self::CLASSES[$subject])) {
            return null;
        }

        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return null;
        }

        return self::CLASSES[$subject]::query()->find((int) $id);
    }

    // The payable a route names ({sessionId}, {groupTherapyId} or {therapyId}), or null.
    //
    // Deliberately reads $request->route(...) rather than the magic ->sessionId/etc. properties: Request::__get() prefers
    // a same-named key from the parsed body/query over the route parameter, so a client could otherwise send e.g.
    // {"therapyId": null, "sessionId": 42} to a /therapies/{id}/transactions URL and have this resolve to an entirely
    // different Session than the URL says -- making the URL purely decorative and the target fully client-controlled.
    public static function fromRoute(Request $request): Therapy|GroupTherapy|Session|null
    {
        if ($request->route('sessionId')) {
            return Session::query()->find($request->route('sessionId'));
        }

        if ($request->route('groupTherapyId')) {
            return GroupTherapy::query()->find($request->route('groupTherapyId'));
        }

        if ($request->route('therapyId')) {
            return Therapy::query()->find($request->route('therapyId'));
        }

        return null;
    }
}

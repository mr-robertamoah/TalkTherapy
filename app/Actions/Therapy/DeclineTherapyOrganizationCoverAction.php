<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\Actions\Organization\GetRetainerCoveringOrganizationAction;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapyStatusEnum;
use App\Exceptions\TherapyException;
use App\Models\OrganizationInvoiceLine;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// SCRUM-616: "I'll pay for this therapy myself" -- a client whose organisation's retainer covers a one-to-one therapy turns
// that cover down for it (for privacy from an employer, say). From then on it isn't covered
// (GetRetainerCoveringOrganizationAction): the client pays as anyone paying for themselves from the next session, and no
// invoice line is written for sessions that start after it (RecordOrganizationInvoiceLineForSessionAction). A session that
// had already started (held, or running at that moment) stays the organisation's: billed when held, readable, never
// charged to the client (review).
//  - One choice per therapy, for good (confirmed by the product owner): the organisation never sees a therapy start and
//    stop being billed, and the choice is confirmed first.
//  - Who: the therapy's client only (Therapy::isUser). The organisation isn't told -- it only stops being billed.
//  - Where (closedBecause()): a therapy that hasn't ended and that a retainer covers now. A therapy paid once for the whole
//    therapy (PER_THERAPY) can't be turned down once one of its sessions has actually started (or been billed) -- the
//    client would then pay the whole price on top of what their organisation pays.
//  - Race (security M2): closedBecause() is asked again under the therapy's row lock -- the lock the held session's line
//    recorder also takes (SessionService::withSessionLock locks a one-to-one therapy's row before the session's), so a
//    line can't be written between the check and the choice.
// The route is behind the organisations switch (SCRUM-600).
class DeclineTherapyOrganizationCoverAction extends Action
{
    public function execute(?Therapy $therapy, ?User $user): Therapy
    {
        if (! $therapy || ! $user || ! $therapy->isUser($user)) {
            throw TherapyException::notAllowed();
        }

        return DB::transaction(function () use ($therapy, $user) {
            // The row lock makes a second answer (a double click, two tabs) wait and then see the first, and keeps a held
            // session's line from landing between the check and the choice.
            $locked = Therapy::query()->whereKey($therapy->id)->lockForUpdate()->firstOrFail();

            if ($locked->organizationCoverDeclined()) {
                throw new TherapyException(__('therapy.org_cover.opt_out.already'), 409);
            }

            if ($reason = self::closedBecause($locked, $user)) {
                throw new TherapyException(__("therapy.org_cover.opt_out.closed_{$reason}"), 422);
            }

            $locked->organization_cover_declined_at = now();
            $locked->save();

            return $locked;
        });
    }

    // Null when $client may turn their organisation's cover down for $therapy now; else why not: ended, not_covered,
    // already_started (see the class comment). $covered: whether a retainer covers it, when the caller already asked.
    public static function closedBecause(Therapy $therapy, User $client, ?bool $covered = null): ?string
    {
        $perTherapy = data_get($therapy->payment_data, 'per') === TherapyPerPaymentEnum::therapy->value;

        return match (true) {
            $therapy->status === TherapyStatusEnum::ended->value => 'ended',
            ! ($covered ?? GetRetainerCoveringOrganizationAction::new()->execute($therapy, $client) !== null) => 'not_covered',
            $perTherapy && (OrganizationInvoiceLine::anySessionBilled($client->id, $therapy) || self::hasStarted($therapy)) => 'already_started',
            default => null,
        };
    }

    // A session of it (not a deleted one) actually ran or is running (review): in session, waiting for its end to be
    // confirmed, or held. One that failed, was abandoned, or is only scheduled (or only asked to start) doesn't count.
    private static function hasStarted(Therapy $therapy): bool
    {
        return Session::query()->where('for_type', Therapy::class)->where('for_id', $therapy->id)
            ->whereIn('status', [SessionStatusEnum::in_session->value, SessionStatusEnum::held_confirmation->value, SessionStatusEnum::held->value])
            ->exists();
    }
}

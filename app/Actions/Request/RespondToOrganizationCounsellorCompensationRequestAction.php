<?php

namespace App\Actions\Request;

use App\Actions\Action;
use App\Actions\Organization\CreateOrganizationCounsellorCompensationAction;
use App\Actions\Organization\EnsureRevenueShareTermsAreAllowedAction;
use App\DTOs\OrganizationCounsellorCompensationDTO;
use App\DTOs\RequestResponseDTO;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Exceptions\OrganizationException;
use App\Models\OrganizationCounsellor;
use App\Models\Request;
use App\Models\User;
use App\Notifications\OrganizationCounsellorCompensationChangeAcceptedNotification;
use App\Notifications\OrganizationCounsellorCompensationChangeRejectedNotification;
use Illuminate\Support\Facades\DB;

class RespondToOrganizationCounsellorCompensationRequestAction extends Action
{
    // Who may respond, and that a pending request even exists to respond to, is already fully
    // gated upstream by EnsureUserCanRespondToRequestAction (its `to`-party + Organization-admin
    // checks already cover this type's `to` being a Counsellor) -- no bespoke authorization
    // action needed here, mirroring RespondToOrganizationCounsellorRequestAction's shape.
    public function execute(RequestResponseDTO $requestResponseDTO)
    {
        $status = is_null($requestResponseDTO->response)
            ? RequestStatusEnum::rejected->value
            : strtoupper($requestResponseDTO->response);

        // SCRUM-541 (P8-1): accepting terms that carry a revenue share locks the counsellor first -- the transaction's
        // first statement, before the request lock and every read (EnsureRevenueShareTermsAreAllowedAction). Resolved
        // before the transaction: a request's `data` and `for`, and an affiliation's counsellor, never change.
        $lockCounsellorId = null;
        if ($status === RequestStatusEnum::accepted->value && ! is_null($requestResponseDTO->request->data['revenueShareBps'] ?? null)) {
            $lockCounsellorId = OrganizationCounsellor::query()->whereKey($requestResponseDTO->request->for_id)->value('counsellor_id');
        }

        return DB::transaction(function () use ($requestResponseDTO, $status, $lockCounsellorId) {
            if (! is_null($lockCounsellorId)) {
                EnsureRevenueShareTermsAreAllowedAction::lockCounsellor($lockCounsellorId);
            }

            $request = Request::query()->lockForUpdate()->findOrFail($requestResponseDTO->request->id);

            if ($request->status != RequestStatusEnum::pending->value) {
                return $request;
            }

            $request->update(['status' => $status]);
            $request = $request->refresh();

            // The proposer of the accepted/rejected round, not whoever clicks accept/reject --
            // preserves SCRUM-123's "who set these terms" accountability through a negotiation
            // that may later flip direction via a counter-offer. Null-safe below for reject --
            // a decline must still succeed even if the proposer's account is since gone.
            $proposer = User::find($request->data['proposedById'] ?? null);

            if ($status === RequestStatusEnum::accepted->value) {
                $affiliation = $request->for;

                // Verified/eligible at propose time only -- the affiliation could have ended
                // since (mirrors RespondToOrganizationCounsellorRequestAction's own re-check of
                // the organization's eligibility at accept time, for the same reason).
                if ($affiliation->status === OrganizationCounsellorStatusEnum::ended->value) {
                    throw new OrganizationException('This affiliation has ended and can no longer accept compensation changes.', 422);
                }

                if (is_null($proposer)) {
                    throw new OrganizationException('The original proposer of these terms no longer exists; this proposal can no longer be accepted.', 422);
                }

                // SCRUM-541 (P8-1): re-checked at accept time, under the counsellor lock taken first above -- since this
                // was proposed, another organisation's share may have been agreed, or this organisation may have stopped
                // being a verified provider. The locked request's own data.
                $revenueShareBps = $request->data['revenueShareBps'] ?? null;

                EnsureRevenueShareTermsAreAllowedAction::new()->execute($affiliation, $revenueShareBps);

                CreateOrganizationCounsellorCompensationAction::new()->execute(
                    OrganizationCounsellorCompensationDTO::new()->fromArray([
                        'user' => $proposer,
                        'organizationCounsellor' => $affiliation,
                        'type' => $request->data['type'] ?? null,
                        'amount' => $request->data['amount'] ?? null,
                        'currency' => $request->data['currency'] ?? null,
                        'percentage' => $request->data['percentage'] ?? null,
                        'basis' => $request->data['basis'] ?? null,
                        'negotiatedRateAmount' => $request->data['negotiatedRateAmount'] ?? null,
                        'revenueShareBps' => $revenueShareBps,
                    ])
                );

                $proposer->notify(new OrganizationCounsellorCompensationChangeAcceptedNotification($request));
            }

            // Reject is a flat decline -- the affiliation's status and any existing compensation
            // terms are never touched, at any round, in either direction (fairness-critical).
            if ($status === RequestStatusEnum::rejected->value) {
                $proposer?->notify(new OrganizationCounsellorCompensationChangeRejectedNotification($request));
            }

            return $request;
        });
    }
}

<?php

namespace App\Actions\Request;

use App\Actions\Action;
use App\DTOs\RequestResponseDTO;
use App\Enums\RequestStatusEnum;
use App\Models\Organization;
use App\Models\Request;
use App\Notifications\OrganizationVerificationRequestRejectedNotification;
use App\Support\BestEffort;
use Illuminate\Support\Facades\DB;

class RespondToOrganizationVerificationRequestAction extends Action
{
    public function execute(RequestResponseDTO $requestResponseDTO)
    {
        // Same lock-and-recheck pattern as RespondToCounsellorVerificationRequestAction, to
        // close the same double-submission race for concurrent responses to one request.
        return DB::transaction(function () use ($requestResponseDTO) {
            $request = Request::query()->lockForUpdate()->findOrFail($requestResponseDTO->request->id);

            if ($request->status != RequestStatusEnum::pending->value) {
                return $request;
            }

            $status = is_null($requestResponseDTO->response)
                ? RequestStatusEnum::rejected->value
                : strtoupper($requestResponseDTO->response);

            // SCRUM-526: a rejection needs a reason (checked again here, under the lock -- this action can be called on
            // its own), kept as data.rejectionReason and sent to the organisation's admins.
            EnsureRequestResponseReasonIsValidAction::ensureGiven($request, $status, $requestResponseDTO->reason);

            $request->update(['status' => $status, ...$request->rejectionReasonAttributes($status, $requestResponseDTO->reason)]);

            $request = $request->refresh();

            if ($request->status == RequestStatusEnum::accepted->value) {
                $request->from->verify();
            }

            if ($request->status == RequestStatusEnum::rejected->value && $request->from instanceof Organization) {
                $this->notifyAdmins($request->from, (string) ($request->data['rejectionReason'] ?? ''));
            }

            return $request;
        });
    }

    // SCRUM-526: every owner and admin of the organisation is told (any of them may fix the details and ask again).
    // Queued after the commit (the notification's afterCommit); never undoes the decision.
    private function notifyAdmins(Organization $organization, string $reason): void
    {
        foreach ($organization->admins()->get() as $admin) {
            BestEffort::attempt(
                fn () => $admin->notify(new OrganizationVerificationRequestRejectedNotification($organization, $reason)),
                'organization-verification-rejected',
                ['organization' => $organization->id, 'user' => $admin->id],
            );
        }
    }
}

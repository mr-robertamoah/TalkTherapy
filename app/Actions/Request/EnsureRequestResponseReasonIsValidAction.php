<?php

namespace App\Actions\Request;

use App\Actions\Action;
use App\Actions\SafeguardingException\EnsureSafeguardingExceptionTermsAction;
use App\DTOs\RequestResponseDTO;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Exceptions\BadRequestException;
use App\Models\Request;

class EnsureRequestResponseReasonIsValidAction extends Action
{
    // `reason` is a RequestResponseDTO field reached straight from client input with no FormRequest in front of it --
    // security review flagged it as unbounded free text that ends up persisted and shown or emailed to another user, so
    // it's validated here rather than left to each consumer. Who reads it: RejectSessionScheduleProposalAction
    // (SCRUM-207), the safeguarding exception approval (SCRUM-381), RespondToRefundRequestAction (TT-7.7c, SCRUM-513), and
    // the per-type actions that keep a rejection's reason (Request::rejectionReasonAttributes(), SCRUM-513). Whether one
    // is required is Request::rejectionReasonPolicy() / approvalReasonRequired(), checked by ensureGiven().
    public function execute(RequestResponseDTO $requestResponseDTO)
    {
        // No response at all is a rejection too (as every RespondTo*RequestAction reads it).
        $status = is_null($requestResponseDTO->response) ? RequestStatusEnum::rejected->value : strtoupper($requestResponseDTO->response);

        if ($requestResponseDTO->request) {
            self::ensureGiven($requestResponseDTO->request, $status, is_string($requestResponseDTO->reason) ? $requestResponseDTO->reason : null);
        }

        if (is_null($requestResponseDTO->reason)) {
            return;
        }

        if (! is_string($requestResponseDTO->reason)) {
            throw new BadRequestException('Reason must be a string.', 422);
        }

        // SCRUM-381: a safeguarding exception's reason may run to 2000 (its own limit).
        $max = $requestResponseDTO->request?->type === RequestTypeEnum::safeguardingException->value
            ? EnsureSafeguardingExceptionTermsAction::MAX_REASON
            : 1000;

        if (mb_strlen($requestResponseDTO->reason) > $max) {
            throw new BadRequestException("Reason must not be greater than {$max} characters.", 422);
        }
    }

    // SCRUM-513: the one check that a required reason was given -- here, before anything is written, and again by
    // RespondToRefundRequestAction under its lock (it can be called on its own).
    public static function ensureGiven(Request $request, string $status, ?string $reason): void
    {
        if (trim((string) $reason) !== '') {
            return;
        }

        $refund = $request->type === RequestTypeEnum::refund->value;

        if ($status === RequestStatusEnum::rejected->value && $request->rejectionReasonPolicy() === Request::REASON_REQUIRED) {
            throw new BadRequestException(match (true) {
                $refund => 'A reason is required to reject a refund request.',
                in_array($request->type, Request::VERIFICATION_TYPES, true) => 'A reason is required to reject a verification request.',
                default => 'A reason is required to reject an application.',
            }, 422);
        }

        if ($status === RequestStatusEnum::accepted->value && $request->approvalReasonRequired()) {
            throw new BadRequestException('A reason is required to approve a refund request.', 422);
        }
    }
}

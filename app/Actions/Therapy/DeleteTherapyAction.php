<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\Actions\Recording\EndSessionRecordingsAction;
use App\DTOs\CreateTherapyDTO;
use App\DTOs\GroupTherapyDTO;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\GroupTherapy;
use App\Models\SessionRecording;
use App\Models\Therapy;
use App\Support\AdminAuthority;
use App\Support\RecordingComplaintHold;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeleteTherapyAction extends Action
{
    public function execute(CreateTherapyDTO|GroupTherapyDTO $dto)
    {
        $therapy = $dto::class == GroupTherapyDTO::class ? $dto->groupTherapy : $dto->therapy;

        // SCRUM-491: decided before anything changes. An administrator "outside" the therapy is one it doesn't involve
        // in oversight (TherapyTrait::involvesInOversight -- a participant, a guardian of its client or a member...;
        // security review M1).
        $outsideAdmin = $dto->user && AdminAuthority::over($dto->user, $therapy);
        $adminDeletesNow = $this->adminDeletesNow($dto, $therapy, $outsideAdmin);

        // SCRUM-556 (security M1): the therapy row, then its unfinished sessions, locked and checked in one transaction
        // with closing them and the delete -- a session waiting for its end, or running past it, refuses the delete for
        // anyone but an administrator (EnsureNoSessionAwaitsItsEndAction), and nothing has changed.
        DB::transaction(function () use ($therapy, $dto) {
            $therapy::query()->lockForUpdate()->findOrFail($therapy->id, ['id']);

            EnsureNoSessionAwaitsItsEndAction::new()->execute($dto->user, $therapy);

            $therapy->endSessions();

            $therapy->starreable()->delete();

            $therapy->delete();
        });

        // SCRUM-491 (review H1/M1, then the user's decision 2026-12-04): the recordings of its sessions (deleted
        // sessions' too) are deleted -- queued after commit, never gated on recording being on, the reconciler as the
        // backstop -- except a session's under an open complaint, which are stopped and kept for a short while
        // (EndSessionRecordingsAction, therapy_deleted). An administrator who ticked "Also delete this therapy's
        // recordings now" has them all deleted at once, complaint or not (admin_deleted); the flag counts only from an
        // administrator the therapy doesn't involve (security review L1/M1: one it does can't use their admin role to
        // delete the recordings of sessions they are close to).
        $reason = $adminDeletesNow ? SessionRecordingDeletionReasonEnum::admin_deleted : SessionRecordingDeletionReasonEnum::therapy_deleted;

        $recordings = SessionRecording::query()
            ->whereHas('session', fn ($query) => $query->where('for_type', $therapy::class)->where('for_id', $therapy->id))
            ->where('status', '!=', SessionRecordingStatusEnum::deleted->value);
        $sessionIds = (clone $recordings)->distinct()->pluck('session_id');

        // Security review M2: the administrator's choice is recorded on the rows in this request, so the reconciler
        // carries it out even if the queued delete never runs.
        if ($adminDeletesNow && $sessionIds->isNotEmpty()) {
            (clone $recordings)->whereNull('admin_delete_requested_at')->update([
                'admin_delete_requested_at' => now(), 'admin_delete_requested_by' => $dto->user->id,
            ]);
        }

        // SCRUM-493 (the user's decision D3): who deleted it, on its recordings, so a recording kept for a complaint is
        // listed on "What we hold about you" for that person only -- never written for an administrator outside it.
        if (! $outsideAdmin && $dto->user && $sessionIds->isNotEmpty()) {
            (clone $recordings)->whereNull('therapy_deleted_by')->update(['therapy_deleted_by' => $dto->user->id]);
        }

        // Security review (M2 of the admin-deletion review): every deletion by an administrator outside the therapy is
        // on record, either kind.
        if ($outsideAdmin) {
            Log::notice('An administrator deleted a therapy.', [
                'admin_user_id' => $dto->user->id,
                'therapy_type' => $therapy instanceof GroupTherapy ? 'group' : 'individual',
                'therapy_id' => $therapy->id,
                'recordings_deleted_now' => $adminDeletesNow,
                'session_ids' => $adminDeletesNow ? $sessionIds->all() : [],
            ]);
        }

        // Security review M3/L1: whoever deleted it is told (TherapyController) that some recordings are retained --
        // only for those a hold really keeps (holds(), so past the cap they don't count).
        $keptRecordings = (clone $recordings)->get();
        $sessionIds->each(fn (int $sessionId) => EndSessionRecordingsAction::queue($sessionId, $reason));

        if ($dto instanceof CreateTherapyDTO) {
            $dto->recordingsKeptForComplaint = ! $adminDeletesNow && $keptRecordings->contains(fn (SessionRecording $recording) => RecordingComplaintHold::holds($recording));
        }

        // TODO dispatch event to frontend

        return $therapy->refresh();
    }

    private function adminDeletesNow(CreateTherapyDTO|GroupTherapyDTO $dto, Therapy|GroupTherapy $therapy, bool $outsideAdmin): bool
    {
        if (! $dto instanceof CreateTherapyDTO || ! $dto->deleteRecordingsNow || ! $dto->user?->isAdmin()) {
            return false;
        }

        if (! $outsideAdmin) {
            Log::notice('An administrator involved in a therapy asked to delete its recordings with it; ignored.', [
                'admin_user_id' => $dto->user->id, 'therapy_id' => $therapy->id,
            ]);

            return false;
        }

        return true;
    }
}

<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\Session;
use App\Models\User;
use App\Support\YourDataScope;
use Illuminate\Support\Facades\Log;
use Throwable;

// SCRUM-493 (TT-3.4f): closing or anonymising an account deletes every session recording the person was in -- the
// other person's access to it goes with it (one file, one row). Each session is a withdrawal by the person
// (WithdrawSessionRecordingConsentAction, reason account_erased), so the user's complaint rule applies unchanged: the
// client's erasure deletes at once; anyone else's, under an open complaint, is deferred (withdrawal_pending_at) and the
// reconciler deletes once nothing holds it. The withdraw rows it writes stay (consents are append-only), and block any
// further ask in those sessions.
//
// Run from User::deleting (closing an account, by the person or an administrator) and again by
// AnonymiseClosedAccountAction (for an account closed before this existed). Never asks SessionRecordingFeature::isOn().
// Only database work and queued jobs (after commit), so it is safe inside the caller's transaction.
class EraseUserSessionRecordingsAction extends Action
{
    // How many sessions' recordings were withdrawn.
    public function execute(User $user): int
    {
        // Not a request that never recorded, or a failed one (no copy of ours; the reconciler deletes the provider's).
        $sessionIds = YourDataScope::sessionRecordings($user)
            ->whereNotIn('status', SessionRecordingStatusEnum::valuesOf([
                SessionRecordingStatusEnum::deleted, SessionRecordingStatusEnum::not_recorded, SessionRecordingStatusEnum::failed,
            ]))
            ->distinct()
            ->pluck('session_id');

        $withdrawn = 0;

        foreach ($sessionIds as $sessionId) {
            $session = Session::withTrashed()->find($sessionId);

            if (! $session) {
                continue;
            }

            try {
                WithdrawSessionRecordingConsentAction::new()->execute($session, $user, SessionRecordingDeletionReasonEnum::account_erased);
                $withdrawn++;
            } catch (Throwable $exception) {
                // Never blocks closing the account; the next anonymisation run tries again.
                Log::error('A closed account\'s session recordings could not all be withdrawn.', [
                    'session_id' => $sessionId, 'error' => class_basename($exception),
                ]);
            }
        }

        return $withdrawn;
    }
}

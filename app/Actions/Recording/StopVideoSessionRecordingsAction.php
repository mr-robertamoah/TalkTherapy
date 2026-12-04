<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Enums\SessionRecordingStatusEnum;
use App\Jobs\StopSessionRecordingJob;
use App\Models\SessionRecording;
use App\Models\VideoSession;
use App\Support\BestEffort;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

// SCRUM-491 (TT-3.4d): the call ended or one of its two people was taken out of it, so its recording stops --
// EndVideoSessionAction and RemovePersonFromLiveCallsAction call this. A normal stop, not a withdrawal: a running
// recording is kept (stopping -> processing, then available), a request still waiting for answers is not_recorded,
// and one still starting is stopped and deleted by the start (SCRUM-490). Never throws: a stop the provider didn't
// take is retried from the queue (StopSessionRecordingJob), and the reconciler after that.
//
// Review (security L-, devops Low 1): it calls the provider, so it runs once the caller's database transaction (if
// any) has committed -- some callers end a call from inside one (e.g. a guardianship removal invalidating video
// consent). With no transaction open it runs at once.
class StopVideoSessionRecordingsAction extends Action
{
    public function execute(VideoSession $videoSession): void
    {
        DB::afterCommit(fn () => $this->stopNow($videoSession));
    }

    private function stopNow(VideoSession $videoSession): void
    {
        $videoSession->recordings()
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf(SessionRecordingStatusEnum::stoppable()))
            ->get()
            ->each(function (SessionRecording $recording) {
                try {
                    StopSessionRecordingAction::new()->execute($recording);
                } catch (Throwable $exception) {
                    $context = ['session_recording_id' => $recording->id];
                    Log::warning('A session recording could not be stopped when its call ended; retrying from the queue.', [...$context, 'error' => class_basename($exception)]);
                    BestEffort::attempt(fn () => StopSessionRecordingJob::dispatch($recording->id)->delay(now()->addSeconds(10)), 'session-recording-stop-retry', $context);
                }
            });
    }
}

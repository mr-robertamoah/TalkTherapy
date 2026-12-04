<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\SessionRecording;

// SCRUM-491 (TT-3.4d): a request to record that didn't get both agreements in time becomes not_recorded. There is
// no decline (the user's decision: a decline looks like no answer), so this is the only way a request ends without
// a recording -- at consent_expires_at, whoever did or didn't answer. ExpireSessionRecordingRequestJob runs it for
// one request when its window closes; the recording reconciler sweeps up any it missed.
//
// Also not_recorded: a request both agreed to (consented_at) whose start never ran -- a lost queue job -- after
// video.recording.reconcile_after_minutes, so it can't hold the call's one active-recording slot for ever. A start
// that does run afterwards finds it no longer consenting and does nothing.
//
// Never asks SessionRecordingFeature::isOn(): ending a request is the safe direction.
class ExpireSessionRecordingRequestsAction extends Action
{
    // How many it ended.
    public function execute(): int
    {
        return SessionRecording::query()
            ->where('status', SessionRecordingStatusEnum::consenting->value)
            ->where(fn ($query) => $this->expired($query))
            ->lazyById()
            ->filter(fn (SessionRecording $recording) => $this->expire($recording))
            ->count();
    }

    // Whether this call ended it (a conditional update: an agreement or a start that won the race keeps it).
    // $announce false: the caller replaces it at once (AskToRecordSessionAction), so there is no change to announce.
    public function expire(SessionRecording $recording, bool $announce = true): bool
    {
        return $recording->transition(
            [SessionRecordingStatusEnum::consenting],
            SessionRecordingStatusEnum::not_recorded,
            [],
            fn ($query) => $this->expired($query),
            $announce,
        );
    }

    private function expired($query): void
    {
        $query->where(fn ($query) => $query
            ->where(fn ($query) => $query->whereNull('consented_at')->where('consent_expires_at', '<=', now()))
            ->orWhere('consented_at', '<=', now()->subMinutes((int) config('video.recording.reconcile_after_minutes'))));
    }
}

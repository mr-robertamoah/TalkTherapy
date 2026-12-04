<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Exceptions\VideoException;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\User;
use App\Services\Recording\RecordingProviders;
use App\Support\SessionRecordingFeature;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

// SCRUM-490 (TT-3.4c): starts a consented recording at the provider (StartSessionRecordingJob runs it). Every status
// change is a conditional update (SessionRecording::transition()), and no database transaction is open while the
// provider is called.
//
// At run time, not only when it was asked for (the SCRUM-489 rules): recording must be on
// (SessionRecordingFeature::isOn()), the session must still pass the eligibility gate for both people, both people's
// current answer must be an agreement to THIS recording (security review: an agreement to an earlier recording in the
// session doesn't carry over), nobody may have withdrawn, and the call must still be open on the provider the
// recording was made for. Otherwise the recording is not_recorded and the provider is never called.
//
// consenting -> starting (our instance id and start_sent_at) -> provider start -> recording; both updates also
// require that no stop was asked for and nobody has withdrawn. A stop asked for meanwhile (a withdrawal, the session
// ending -- stop_requested_at) wins: whatever the provider started is stopped and deleted at once.
class StartSessionRecordingAction extends Action
{
    public function execute(SessionRecording $recording): void
    {
        $recording->refresh();

        if ($recording->status !== SessionRecordingStatusEnum::consenting) {
            return;
        }

        if ($recording->stop_requested_at || ! $this->mayStart($recording)) {
            $recording->transition([SessionRecordingStatusEnum::consenting], SessionRecordingStatusEnum::not_recorded);

            return;
        }

        $moved = $recording->transition(
            [SessionRecordingStatusEnum::consenting],
            SessionRecordingStatusEnum::starting,
            ['provider_instance_id' => $recording->provider_instance_id ?? (string) Str::uuid(), 'start_sent_at' => now()],
            $this->stillWanted(...),
        );

        if (! $moved) {
            return;
        }

        try {
            $providerId = app(RecordingProviders::class)->forRecording($recording)->start($recording->videoSession, $recording);
        } catch (Throwable $exception) {
            // Not retried: a start that reached the provider but whose answer was lost would start a second one. If it
            // did start, the reconciler finds it matched to a failed recording and stops and deletes it.
            $recording->transition([SessionRecordingStatusEnum::starting], SessionRecordingStatusEnum::failed);
            Log::error('A session recording could not be started at the provider.', [
                'session_recording_id' => $recording->id,
                'error' => class_basename($exception),
            ]);

            return;
        }

        // Daily answers with our instance id (its own id comes later, from the reconciler); the fake with its own.
        $ids = $providerId !== $recording->provider_instance_id ? ['provider_recording_id' => $providerId] : [];

        if ($recording->transition([SessionRecordingStatusEnum::starting], SessionRecordingStatusEnum::recording, $ids, $this->stillWanted(...))) {
            return;
        }

        // Still wanted, just moved on by someone else (the reconciler confirming it): only the ids are recorded.
        if (! $recording->stop_requested_at && ! $recording->isTerminal() && ! SessionRecordingConsent::sessionHasWithdrawal($recording->session_id)) {
            if ($ids) {
                SessionRecording::query()->whereKey($recording->id)->whereNull('provider_recording_id')->update($ids);
            }

            return;
        }

        $this->abandon($recording, $ids);
    }

    // The start's conditional updates also need no stop asked for and nobody in the session having withdrawn.
    private function stillWanted($query): void
    {
        $query->whereNull('stop_requested_at')->whereNotExists(fn ($consents) => $consents
            ->from('session_recording_consents')
            ->whereColumn('session_recording_consents.session_id', 'session_recordings.session_id')
            ->where('decision', SessionRecordingConsentDecisionEnum::withdraw->value));
    }

    // A stop (or a withdrawal) came while the provider was starting: stop what was started and delete it all, through
    // the one delete path.
    private function abandon(SessionRecording $recording, array $ids): void
    {
        if ($ids && ! $recording->provider_recording_id) {
            SessionRecording::query()->whereKey($recording->id)->whereNull('provider_recording_id')->update($ids);
            $recording->refresh();
        }

        // The delete path stops a recording it finds starting or recording; one already deleted meanwhile is stopped here.
        if ($recording->isTerminal()) {
            try {
                app(RecordingProviders::class)->forRecording($recording)->stop($recording);
            } catch (Throwable $exception) {
                Log::warning('A recording stopped while starting could not be stopped at the provider; the reconciler will stop it.', [
                    'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                ]);
            }
        }

        DeleteSessionRecordingAction::new()->execute($recording, DeleteSessionRecordingAction::reasonForStopWhileStarting($recording->session_id));
    }

    private function mayStart(SessionRecording $recording): bool
    {
        $videoSession = $recording->videoSession;
        $session = $recording->session;

        if (! SessionRecordingFeature::isOn()
            || ! $videoSession || $videoSession->isEnded() || $videoSession->provider !== $recording->provider
            || ! $session || ! $session->for instanceof Therapy) {
            return false;
        }

        $people = array_filter([
            $session->for->addedby_type === User::class ? $session->for->addedby : null,
            $session->for->counsellor?->user,
        ]);

        if (count($people) !== 2) {
            return false;
        }

        try {
            foreach ($people as $person) {
                EnsureRecordingIsAllowedForSessionAction::new()->execute($session, $person);
            }
        } catch (VideoException) {
            return false;
        } catch (Throwable $exception) {
            // Anything else the gate throws refuses too (fails closed), and is worth a look.
            report($exception);

            return false;
        }

        if (SessionRecordingConsent::sessionHasWithdrawal($session->id)) {
            return false;
        }

        $answers = SessionRecordingConsent::currentForSession($session->id);

        foreach ($people as $person) {
            $answer = $answers->get($person->id);

            if (! $answer?->isAgreement() || (int) $answer->session_recording_id !== (int) $recording->id) {
                return false;
            }
        }

        return true;
    }
}

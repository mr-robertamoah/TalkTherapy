<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\DTOs\Recording\RecordingArtifact;
use App\Enums\RecordingProviderStateEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\SessionRecording;
use App\Services\Recording\RecordingProviderException;
use App\Services\Recording\RecordingProviders;
use App\Support\SchedulerOnce;
use App\Support\SessionRecordingFeature;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

// SCRUM-493 (TT-3.4f): brings a finished recording in from its provider -- the provider's file is saved on our private
// session_recordings disk, checked (its size, and a SHA-256 of what we stored against what we fetched), and only then is
// the provider's copy deleted (provider_deleted_at). Run by CopyInSessionRecordingJob, queued when a recording reaches
// processing (StopSessionRecordingAction, the reconciler) and again by the reconciler for any left there.
//
// The SCRUM-490 rule (L6): disk and path are set only by a conditional update while the row is still processing and not
// deleted. If that update doesn't apply -- a withdrawal, a participant's delete or an erasure deleted it meanwhile -- the
// file just stored is deleted before giving up, so a race never leaves a file behind. Each attempt stores under its own
// random name, so two runs racing can only ever delete their own file. The row is never held in a transaction while the
// provider or the disk is called.
//
// When it becomes available, its due date is set: now + video.recording.retention_days, or the earlier date it already
// has (a deleted therapy's recording kept for a complaint has a shortened one) -- never overwritten with a later one.
//
// Re-checks SessionRecordingFeature::isOn() when it runs (the SCRUM-489 rule): switched off, nothing is fetched and the
// recording waits at processing (the reconciler queues it again). Unlike the start, the eligibility gate isn't run: it
// refuses once the session is over, which is always the case here (the same reasoning as the stop, SCRUM-490).
class CopyInSessionRecordingAction extends Action
{
    public const DISK = 'session_recordings';

    // Far beyond a 3-hour audio-only file (~1 MB a minute); anything bigger isn't one of ours.
    public const MAX_BYTES = 1024 * 1024 * 1024;

    // Inside CopyInSessionRecordingJob's timeout (itself under the queue's retry_after). A 90-minute audio file is about
    // 90 MB; whether Daily serves it that fast is a SCRUM-317 check.
    public const DOWNLOAD_TIMEOUT_SECONDS = 75;

    public const COPIED = 'copied';

    // The provider hasn't finished the file yet: try again later.
    public const NOT_READY = 'not_ready';

    // Nothing to do (no longer processing, already copied, set to be deleted, or recording switched off).
    public const SKIPPED = 'skipped';

    public function execute(SessionRecording $recording): string
    {
        $recording->refresh();

        if ($recording->status !== SessionRecordingStatusEnum::processing || $recording->deleted_at || $recording->path || $recording->admin_delete_requested_at) {
            return self::SKIPPED;
        }

        if (! SessionRecordingFeature::isOn()) {
            if (SchedulerOnce::key("session-recording-copy-in-off:{$recording->id}:".now()->toDateString(), now()->addDay())) {
                Log::warning('A finished session recording is waiting to be copied in: recording is switched off.', ['session_recording_id' => $recording->id]);
            }

            return self::SKIPPED;
        }

        $provider = app(RecordingProviders::class)->forRecording($recording);

        if (! $recording->provider_ready_at) {
            $status = $provider->status($recording);

            if ($status->state !== RecordingProviderStateEnum::ready) {
                return self::NOT_READY;
            }

            SessionRecording::query()->whereKey($recording->id)
                ->where('status', SessionRecordingStatusEnum::processing->value)
                ->whereNull('provider_ready_at')
                ->update(['provider_ready_at' => now(), 'duration_seconds' => $status->durationSeconds ?? $recording->duration_seconds]);
            $recording->refresh();
        }

        $disk = Storage::disk(self::DISK);
        $path = sprintf('%d/%d-%s.m4a', $recording->session_id, $recording->id, Str::random(32));

        $this->store($provider->artifact($recording), $disk, $path, $recording);

        $copied = $recording->transition(
            [SessionRecordingStatusEnum::processing],
            SessionRecordingStatusEnum::available,
            ['disk' => self::DISK, 'path' => $path, 'available_at' => now()],
            fn ($query) => $query->whereNull('deleted_at')->whereNull('path')->whereNull('admin_delete_requested_at'),
        );

        if (! $copied) {
            $disk->delete($path);
            Log::info('A session recording was deleted while it was being copied in; the copy was discarded.', ['session_recording_id' => $recording->id]);

            return self::SKIPPED;
        }

        $this->setDueDate($recording);
        $this->deleteProviderCopy($provider, $recording);

        return self::COPIED;
    }

    // Saves the artifact at $path and checks it; throws (leaving nothing at $path) when it can't.
    private function store(RecordingArtifact $artifact, Filesystem $disk, string $path, SessionRecording $recording): void
    {
        $temp = null;

        try {
            if ($artifact->localFile) {
                $source = $artifact->localFile;
            } elseif ($artifact->downloadUrl) {
                $source = $temp = $this->download($artifact->downloadUrl, $recording);
            } elseif ($artifact->disk && $artifact->path) {
                $source = $temp = $this->tempFile();
                $in = Storage::disk($artifact->disk)->readStream($artifact->path);
                $out = fopen($temp, 'wb');
                stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
            } else {
                throw new RecordingProviderException("The provider gave nothing to copy in for session recording {$recording->id}.");
            }

            clearstatcache(true, $source);
            $size = is_file($source) ? (int) filesize($source) : 0;

            if ($size <= 0 || $size > self::MAX_BYTES) {
                throw new RecordingProviderException("Session recording {$recording->id}'s file is empty or too large ({$size} bytes).");
            }

            $hash = hash_file('sha256', $source);
            $stream = fopen($source, 'rb');

            try {
                $disk->writeStream($path, $stream);
            } finally {
                is_resource($stream) && fclose($stream);
            }

            try {
                $this->verify($disk, $path, $size, $hash, $recording);
            } catch (Throwable $exception) {
                $disk->delete($path);

                throw $exception;
            }
        } finally {
            if ($temp && is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    // Daily's short-lived access link: fetched to a temporary file, never logged -- a failure is rethrown without the
    // link (a connection error's message would carry it into the logs and the failed-jobs table).
    private function download(string $url, SessionRecording $recording): string
    {
        $temp = $this->tempFile();

        try {
            $response = Http::timeout(self::DOWNLOAD_TIMEOUT_SECONDS)->withOptions(['sink' => $temp])->get($url);
        } catch (Throwable $exception) {
            @unlink($temp);

            throw new RecordingProviderException("Session recording {$recording->id}'s file could not be downloaded (".class_basename($exception).').');
        }

        if (! $response->successful()) {
            @unlink($temp);

            throw new RecordingProviderException("Session recording {$recording->id}'s file could not be downloaded (HTTP {$response->status()}).");
        }

        // A length the provider sent must match what arrived.
        $expected = $response->header('Content-Length');
        clearstatcache(true, $temp);

        if ($expected !== '' && ctype_digit($expected) && (int) $expected !== (int) filesize($temp)) {
            @unlink($temp);

            throw new RecordingProviderException("Session recording {$recording->id}'s download was cut short.");
        }

        return $temp;
    }

    private function verify(Filesystem $disk, string $path, int $size, string $hash, SessionRecording $recording): void
    {
        if ((int) $disk->size($path) !== $size) {
            throw new RuntimeException("Session recording {$recording->id}'s stored copy has the wrong size.");
        }

        $stream = $disk->readStream($path);
        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        fclose($stream);

        if (! hash_equals($hash, hash_final($context))) {
            throw new RuntimeException("Session recording {$recording->id}'s stored copy doesn't match what was fetched.");
        }
    }

    // The earlier of now + retention_days and any due date it already has -- one conditional update, so a shortened
    // date written meanwhile is never replaced by a later one.
    private function setDueDate(SessionRecording $recording): void
    {
        $due = now()->addDays((int) config('video.recording.retention_days'));

        SessionRecording::query()->whereKey($recording->id)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $due))
            ->update(['expires_at' => $due]);

        $recording->refresh();
    }

    // Our copy is safe, so the provider's goes. A failure is logged; the reconciler retries it.
    private function deleteProviderCopy($provider, SessionRecording $recording): void
    {
        if (! $recording->provider_recording_id && ! $recording->provider_instance_id) {
            return;
        }

        try {
            $provider->deleteProviderCopy($recording);
        } catch (Throwable $exception) {
            Log::warning('A copied-in session recording\'s provider copy could not be deleted yet; the reconciler will retry.', [
                'session_recording_id' => $recording->id, 'error' => class_basename($exception),
            ]);

            return;
        }

        $recording->forceFill(['provider_deleted_at' => now()])->save();
    }

    private function tempFile(): string
    {
        $temp = tempnam(sys_get_temp_dir(), 'tt-recording-');

        if ($temp === false) {
            throw new RuntimeException('Could not create a temporary file for a session recording.');
        }

        return $temp;
    }
}

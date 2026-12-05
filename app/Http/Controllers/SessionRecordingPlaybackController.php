<?php

namespace App\Http\Controllers;

use App\Actions\Admin\RecordAdminContentReadAction;
use App\Actions\Recording\CopyInSessionRecordingAction;
use App\Actions\Recording\EnsureUserCanPlaySessionRecordingAction;
use App\Exceptions\SessionRecordingUnavailableException;
use App\Models\AdminContentAccess;
use App\Models\Report;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Support\FailureResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

// SCRUM-493 (TT-3.4f): playing a session recording. A play link is asked for (POST, so a page never carries a link that
// outlives it) and is a temporary signed URL to the stream, valid LINK_SECONDS (5 minutes at most) and bound to the
// person it was made for. The stream route also needs the session (auth) and re-runs the access check on every request,
// each Range request included (EnsureUserCanPlaySessionRecordingAction) -- the link is never authorisation by itself.
// It streams our own copy through the app (never a storage or provider URL), inline, with HTTP Range, uncached and
// unsniffable. Every refusal is the same 404.
//
// An administrator plays through a report (the complaint-review unlock): each play link made is logged as an admin
// content read (session_recording, about the session).
class SessionRecordingPlaybackController extends Controller
{
    public const LINK_SECONDS = 300;

    // The type we serve, whatever the file claims: recordings are audio-only MPEG-4 (.m4a).
    public const CONTENT_TYPE = 'audio/mp4';

    private const CHUNK = 65536;

    public function link(Request $request): JsonResponse
    {
        try {
            $recording = SessionRecording::query()->find($request->route('recordingId'));
            EnsureUserCanPlaySessionRecordingAction::new()->execute($request->user(), $recording);

            return $this->linkResponse($recording, $request->user()->id);
        } catch (Throwable $th) {
            return $this->failure($th);
        }
    }

    public function adminLink(Request $request): JsonResponse
    {
        try {
            $recording = SessionRecording::query()->find($request->route('recordingId'));
            $report = Report::query()->find($request->route('report'));
            EnsureUserCanPlaySessionRecordingAction::new()->execute($request->user(), $recording, $report ?? throw new SessionRecordingUnavailableException);

            RecordAdminContentReadAction::new()->execute($request->user(), AdminContentAccess::SESSION_RECORDING, Session::withTrashed()->findOrFail($recording->session_id));

            return $this->linkResponse($recording, $request->user()->id, $report->id);
        } catch (Throwable $th) {
            return $this->failure($th);
        }
    }

    public function stream(Request $request): Response
    {
        try {
            // Bound to the person it was made for: someone else's link is refused even though they're signed in.
            if ((string) $request->query('viewer') !== (string) $request->user()?->id) {
                throw new SessionRecordingUnavailableException;
            }

            $recording = SessionRecording::query()->find($request->route('recordingId'));
            $report = $request->query('report') !== null ? Report::query()->find($request->query('report')) : null;

            if ($request->query('report') !== null && ! $report) {
                throw new SessionRecordingUnavailableException;
            }

            EnsureUserCanPlaySessionRecordingAction::new()->execute($request->user(), $recording, $report);

            return $this->audio($request, $recording);
        } catch (Throwable $th) {
            return $this->failure($th);
        }
    }

    private function linkResponse(SessionRecording $recording, int $viewerId, ?int $reportId = null): JsonResponse
    {
        $url = URL::temporarySignedRoute('recordings.stream', now()->addSeconds(self::LINK_SECONDS), array_filter([
            'recordingId' => $recording->id,
            'viewer' => $viewerId,
            'report' => $reportId,
        ]));

        return response()->json(['url' => $url, 'expiresInSeconds' => self::LINK_SECONDS]);
    }

    // Our copy, streamed: one byte range (Range: bytes=a-b, a-, or -n) as a 206, the whole file otherwise. A range that
    // can't be met is a 416; a Range header we don't understand (several ranges, another unit, a reversed range) is
    // ignored, as RFC 9110 allows. Only ever from the session_recordings disk, never one the row names.
    private function audio(Request $request, SessionRecording $recording): Response
    {
        if ($recording->disk !== CopyInSessionRecordingAction::DISK) {
            throw new SessionRecordingUnavailableException;
        }

        $disk = Storage::disk(CopyInSessionRecordingAction::DISK);

        if (! $disk->exists($recording->path)) {
            throw new SessionRecordingUnavailableException;
        }

        $size = (int) $disk->size($recording->path);
        $headers = [
            'Content-Type' => self::CONTENT_TYPE,
            'Content-Disposition' => 'inline; filename="session-recording.m4a"',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
        ];

        $range = $this->range((string) $request->header('Range', ''), $size);

        if ($range === false) {
            return response('', 416, [...$headers, 'Content-Range' => "bytes */{$size}"]);
        }

        [$start, $end] = $range ?? [0, $size - 1];
        $length = max(0, $end - $start + 1);
        $path = $recording->path;

        $headers['Content-Length'] = (string) $length;

        if ($range !== null) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        return response()->stream(function () use ($disk, $path, $start, $length) {
            $stream = $disk->readStream($path);

            try {
                $this->skip($stream, $start);
                $remaining = $length;

                while ($remaining > 0 && ! feof($stream)) {
                    $chunk = fread($stream, min(self::CHUNK, $remaining));

                    if ($chunk === false || $chunk === '') {
                        break;
                    }

                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
            } finally {
                is_resource($stream) && fclose($stream);
            }
        }, $range === null ? 200 : 206, $headers);
    }

    // [start, end] for a single satisfiable byte range, null for no (or an ignored) Range header, false for one that
    // can't be met.
    private function range(string $header, int $size): array|false|null
    {
        if ($header === '' || ! preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) || ($m[1] === '' && $m[2] === '')) {
            return null;
        }

        if ($m[1] === '') {
            $suffix = (int) $m[2];

            return $suffix === 0 || $size === 0 ? false : [max(0, $size - $suffix), $size - 1];
        }

        $start = (int) $m[1];

        // Review R14: a reversed range (a-b with b < a) is invalid, not unsatisfiable -- ignored, as RFC 9110 says.
        if ($m[2] !== '' && (int) $m[2] < $start) {
            return null;
        }

        $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);

        return $start >= $size ? false : [$start, $end];
    }

    // To the range's start: a seek where the stream allows it (local disk), else read past (object storage).
    private function skip($stream, int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }

        if (stream_get_meta_data($stream)['seekable'] && fseek($stream, $bytes) === 0) {
            return;
        }

        while ($bytes > 0 && ! feof($stream)) {
            $read = fread($stream, min(self::CHUNK, $bytes));

            if ($read === false || $read === '') {
                return;
            }

            $bytes -= strlen($read);
        }
    }

    private function failure(Throwable $th): JsonResponse
    {
        $status = $this->statusFor($th);

        if ($status === 500) {
            report($th);
        }

        return response()->json(FailureResponse::withCode(['message' => $this->messageFor($th, $status)], $th), $status, [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}

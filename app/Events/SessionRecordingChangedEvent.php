<?php

namespace App\Events;

use App\Support\BestEffortBroadcast;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

// SCRUM-491 (TT-3.4d): a session's recording status changed, on the session's private sessions.{id} channel (the
// same channel and convention as VideoSessionStatusChangedEvent). The payload is ONLY the public status --
// 'requested', 'recording' or 'not_recording' (SessionRecordingStatusEnum::publicStatus()) -- and its version (the
// session's recording_status_version; a browser drops an event whose version isn't higher than the last it has):
// never a user id, a recording id, a reason, or who asked, agreed, declined or withdrew (the SCRUM-489 broadcast
// rule). Sent by SessionRecording::announceIfChanged(), after commit, only when the session's public status changes.
class SessionRecordingChangedEvent implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(private int $sessionId, private string $status, private int $version)
    {
        //
    }

    public static function sendAfterCommit(int $sessionId, string $status, int $version): void
    {
        BestEffortBroadcast::send(new self($sessionId, $status, $version));
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("sessions.{$this->sessionId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'video-session.recording-changed';
    }

    public function broadcastWith(): array
    {
        return ['status' => $this->status, 'version' => $this->version];
    }
}

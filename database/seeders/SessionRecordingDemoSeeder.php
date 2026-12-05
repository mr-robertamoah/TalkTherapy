<?php

namespace Database\Seeders;

use App\Actions\Recording\CopyInSessionRecordingAction;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\Profession;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\User;
use App\Models\VideoSession;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// SCRUM-494 (TT-3.4g, SCRUM-29): session recording. Passwords: "password".
// - "Recording Demo Therapy": a 1:1, adult, non-anonymous, private therapy -- client `recording_demo_client`, counsellor
//   `recording_demo_counsellor` (Dr. Recording DemoCounsellor) -- with:
//   - "Recording Demo Session" (held yesterday, its fake call ended) and one stored recording of it: `available`, on the
//     session_recordings disk (a copy of resources/recording/fake-silent.m4a, one second of silence), provider `fake`,
//     its provider copy already deleted, due at created_at + RECORDING_RETENTION_DAYS, both people's agreement to it
//     written through SessionRecordingConsent::record() (append-only);
//   - "Recording Demo Live Session": online and in progress, to ask for, agree to and withdraw from a recording live.
// Nothing here switches recording on: the therapy page's card and playback need RECORDING_ENABLED=true and
// VIDEO_PROVIDER=fake (see documentation/features/scrum-29-session-recording.md). Safe to run again: skipped once the
// client exists, except that a stored file gone from the disk (storage cleared) is put back.
class SessionRecordingDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const CLIENT = 'recording_demo_client';

    public const COUNSELLOR = 'recording_demo_counsellor';

    public const THERAPY = 'Recording Demo Therapy';

    public const SESSION = 'Recording Demo Session';

    public const LIVE_SESSION = 'Recording Demo Live Session';

    public const FAKE_FILE = 'recording/fake-silent.m4a';

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        if (User::query()->where('username', self::CLIENT)->exists()) {
            $this->restoreMissingFile();

            return;
        }

        DB::transaction(function () {
            $client = $this->person(self::CLIENT, 'Recording', 'DemoClient', 34);
            $counsellor = $this->counsellor();

            $therapy = $client->addedTherapies()->create([
                'name' => self::THERAPY,
                'background_story' => 'Seeded adult 1:1 therapy for trying session recording: a stored recording to play or delete, and a live session to record (SCRUM-494).',
                'counsellor_id' => $counsellor->id,
                'session_type' => 'ONCE',
                'payment_type' => 'FREE',
                'allow_in_person' => false,
                'anonymous' => false,
                'public' => false,
                'client_was_minor_at_creation' => false,
                'status' => TherapyStatusEnum::in_session->value,
            ]);

            $held = $this->session($counsellor, $therapy, self::SESSION, now()->subDay()->setTime(10, 0), now()->subDay()->setTime(11, 0), SessionStatusEnum::held, ended: true);
            $this->session($counsellor, $therapy, self::LIVE_SESSION, now()->subMinutes(5), now()->addHours(2), SessionStatusEnum::in_session);

            $this->storedRecording($held, $client, $counsellor->user);
        });
    }

    private function person(string $username, string $first, string $last, int $age): User
    {
        return User::factory()->create([
            'firstName' => $first, 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears($age)->toDateString(), 'country' => 'Ghana',
        ]);
    }

    private function counsellor(): Counsellor
    {
        $user = $this->person(self::COUNSELLOR, 'Recording', 'DemoCounsellor', 42);

        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. Recording DemoCounsellor',
            'about' => 'Seeded counsellor for trying session recording (SCRUM-494).',
            'email' => $user->email,
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            // A real one (or none), so this seeder also runs alone on an existing database.
            'profession_id' => Profession::query()->orderBy('id')->value('id'),
            'contact_visible' => true,
        ]);
        // Verified and not ended (SCRUM-31: a verified counsellor needs an end date too).
        $counsellor->forceFill(['verified_at' => now()->subMonths(2), 'verification_expires_at' => now()->addMonths(10)])->save();

        return $counsellor;
    }

    private function session(Counsellor $counsellor, Therapy $therapy, string $name, $start, $end, SessionStatusEnum $status, bool $ended = false): Session
    {
        $session = $counsellor->addedSessions()->make([
            'name' => $name,
            'about' => 'Seeded online session for trying session recording (SCRUM-494).',
            'type' => SessionTypeEnum::online->value,
            'status' => $status->value,
            'payment_type' => 'FREE',
            'start_time' => $start->copy()->utc(),
            'end_time' => $end->copy()->utc(),
            'ended_at' => $ended ? $end->copy()->utc() : null,
        ]);
        $session->for()->associate($therapy);
        $session->save();

        return $session;
    }

    // The state a recording reaches on the fake provider after both agreed, the call ended and the copy-in ran.
    private function storedRecording(Session $session, User $client, User $counsellorUser): void
    {
        $start = $session->start_time->copy();
        $call = VideoSession::create([
            'session_id' => $session->id, 'provider' => 'fake', 'provider_room_id' => "fake-session-{$session->id}",
            'started_at' => $start, 'ended_at' => $session->end_time,
        ]);

        $recording = new SessionRecording;
        $recording->forceFill([
            'video_session_id' => $call->id,
            'session_id' => $session->id,
            'requested_by_user_id' => $counsellorUser->id,
            'status' => SessionRecordingStatusEnum::available,
            'provider' => 'fake',
            'provider_instance_id' => (string) Str::uuid(),
            'provider_recording_id' => 'fake-rec-'.Str::lower(Str::random(12)),
            'consent_expires_at' => $start->copy()->addMinutes(7),
            'consented_at' => $start->copy()->addMinutes(6),
            'start_sent_at' => $start->copy()->addMinutes(6),
            'provider_ready_at' => $session->end_time->copy()->addMinutes(2),
            'duration_seconds' => 1,
            'available_at' => $session->end_time->copy()->addMinutes(3),
            'provider_deleted_at' => $session->end_time->copy()->addMinutes(3),
            'created_at' => $start->copy()->addMinutes(5),
            'updated_at' => $session->end_time->copy()->addMinutes(3),
        ])->save();

        // Both agreements name this recording (what playback checks); the counsellor asked, then both agreed.
        foreach ([$counsellorUser, $client] as $person) {
            SessionRecordingConsent::record($session, $person, SessionRecordingConsentDecisionEnum::agree, $recording);
        }

        // The copy-in's naming ({session}/{recording}-{random}.m4a), so the delete path finds it by its prefix.
        $path = sprintf('%d/%d-%s.m4a', $session->id, $recording->id, Str::random(32));
        $this->putFakeFile($path);
        $recording->forceFill(['disk' => CopyInSessionRecordingAction::DISK, 'path' => $path])->save();

        // The copy-in's due-date rule: created_at + RECORDING_RETENTION_DAYS.
        CopyInSessionRecordingAction::setDueDate($recording);
    }

    // A re-run on a database whose storage was cleared: the stored recording's file is put back, never a new row.
    private function restoreMissingFile(): void
    {
        $recording = SessionRecording::query()
            ->whereHas('session', fn ($query) => $query->where('name', self::SESSION))
            ->where('status', SessionRecordingStatusEnum::available->value)
            ->whereNotNull('path')
            ->first();

        if ($recording && ! Storage::disk(CopyInSessionRecordingAction::DISK)->exists($recording->path)) {
            $this->putFakeFile($recording->path);
        }
    }

    private function putFakeFile(string $path): void
    {
        Storage::disk(CopyInSessionRecordingAction::DISK)->put($path, file_get_contents(resource_path(self::FAKE_FILE)));
    }
}

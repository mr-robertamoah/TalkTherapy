<?php

namespace Database\Seeders;

use App\Actions\Recording\CopyInSessionRecordingAction;
use App\Actions\Recording\EndSessionRecordingsAction;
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
use Throwable;

// SCRUM-494 (TT-3.4g, SCRUM-29): session recording. Passwords: "password".
// - "Recording Demo Therapy": a 1:1, adult, non-anonymous, private therapy -- client `recording_demo_client`, counsellor
//   `recording_demo_counsellor` (Dr. Recording DemoCounsellor) -- with:
//   - "Recording Demo Session" (held yesterday, its fake call ended) and one stored recording of it: `available`, on the
//     session_recordings disk (a copy of resources/recording/fake-silent.m4a, one second of silence), provider `fake`,
//     its provider copy already deleted, due at created_at + RECORDING_RETENTION_DAYS, both people's agreement to it
//     written through SessionRecordingConsent::record() (append-only);
//   - "Recording Demo Live Session": online and in progress, to ask for, agree to and withdraw from a recording live.
// Nothing here switches recording on: the therapy page's card and playback need RECORDING_ENABLED=true and
// VIDEO_PROVIDER=fake (see documentation/features/scrum-29-session-recording.md).
//
// Running it again resets the demo (review 6) and is otherwise a no-op: the accounts and therapy are never made twice;
// a stored recording that QA used up (deleted, withdrawn, set to be deleted, past its due date) is replaced by a fresh
// one in a new held session; a stored file gone from the disk is put back; and a live session that was withdrawn in, has
// used up its asks or is no longer in progress is replaced by a fresh one (the old one marked held).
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

        $client = User::query()->where('username', self::CLIENT)->first();

        if ($client) {
            $therapy = Therapy::query()->where('addedby_type', $client->getMorphClass())->where('addedby_id', $client->id)->where('name', self::THERAPY)->first();
            $counsellor = $therapy?->counsellor;

            // Someone took the demo apart by hand (deleted the therapy, changed its counsellor): leave it alone.
            if (! $therapy || $counsellor?->user?->username !== self::COUNSELLOR) {
                return;
            }
        } else {
            [$client, $counsellor, $therapy] = DB::transaction(fn () => $this->accountsAndTherapy());
        }

        $this->ensureLiveSession($therapy, $counsellor);
        $this->ensureStoredRecording($therapy, $client, $counsellor);
    }

    /** @return array{User, Counsellor, Therapy} */
    private function accountsAndTherapy(): array
    {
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

        return [$client, $counsellor, $therapy];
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

    private function sessions(Therapy $therapy, string $name)
    {
        return Session::query()->where('for_type', $therapy->getMorphClass())->where('for_id', $therapy->id)->where('name', $name);
    }

    // A live session someone can still ask in: in progress, before its end time, nobody has withdrawn, asks left.
    private function ensureLiveSession(Therapy $therapy, Counsellor $counsellor): void
    {
        $live = $this->sessions($therapy, self::LIVE_SESSION)->latest('id')->first();

        $usable = $live
            && $live->status === SessionStatusEnum::in_session->value
            && $live->end_time->isFuture()
            && ! SessionRecordingConsent::sessionHasWithdrawal($live->id)
            && SessionRecording::query()->where('session_id', $live->id)->count() < (int) config('video.recording.max_asks_per_session');

        if ($usable) {
            return;
        }

        DB::transaction(function () use ($live, $therapy, $counsellor) {
            // The used-up one is over: marked held, and anything of it still recording is stopped (kept) from the queue.
            if ($live && $live->status === SessionStatusEnum::in_session->value) {
                $live->forceFill(['status' => SessionStatusEnum::held->value, 'ended_at' => now()])->save();
                EndSessionRecordingsAction::queue($live->id);
            }

            $this->session($counsellor, $therapy, self::LIVE_SESSION, now()->subMinutes(5), now()->addHours(2), SessionStatusEnum::in_session);
        });
    }

    // A stored recording both people can still play: if the latest one is gone or used up, a fresh one in a new held
    // session; if it is fine but its file is missing, the file is put back.
    private function ensureStoredRecording(Therapy $therapy, User $client, Counsellor $counsellor): void
    {
        $recording = SessionRecording::query()
            ->whereIn('session_id', $this->sessions($therapy, self::SESSION)->select('id'))
            ->latest('id')
            ->first();

        $usable = $recording
            && $recording->status === SessionRecordingStatusEnum::available
            && $recording->path && ! $recording->deleted_at
            && ! $recording->withdrawal_pending_at && ! $recording->admin_delete_requested_at && ! $recording->kept_after_therapy_deletion_at
            && (! $recording->expires_at || $recording->expires_at->isFuture())
            && ! SessionRecordingConsent::sessionHasWithdrawal($recording->session_id);

        if (! $usable) {
            $this->storedRecording($therapy, $client, $counsellor);

            return;
        }

        if (! Storage::disk(CopyInSessionRecordingAction::DISK)->exists($recording->path)) {
            $this->putFakeFile($recording->path);
        }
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

    // The state a recording reaches on the fake provider after both agreed, the call ended and the copy-in ran: a held
    // session yesterday, its ended call, the recording and both agreements. The file is written last inside the
    // transaction (a failed write rolls the rows back), and deleted again if the commit itself fails (review 11).
    private function storedRecording(Therapy $therapy, User $client, Counsellor $counsellor): void
    {
        $path = null;

        try {
            DB::transaction(function () use ($therapy, $client, $counsellor, &$path) {
                $session = $this->session($counsellor, $therapy, self::SESSION, now()->subDay()->setTime(10, 0), now()->subDay()->setTime(11, 0), SessionStatusEnum::held, ended: true);
                $start = $session->start_time->copy();
                $end = $session->end_time->copy();

                $call = VideoSession::create([
                    'session_id' => $session->id, 'provider' => 'fake', 'provider_room_id' => "fake-session-{$session->id}",
                    'started_at' => $start, 'ended_at' => $end,
                ]);

                $recording = new SessionRecording;
                $recording->forceFill([
                    'video_session_id' => $call->id,
                    'session_id' => $session->id,
                    'requested_by_user_id' => $counsellor->user_id,
                    'status' => SessionRecordingStatusEnum::available,
                    'provider' => 'fake',
                    'provider_instance_id' => (string) Str::uuid(),
                    'provider_recording_id' => 'fake-rec-'.Str::lower(Str::random(12)),
                    'consent_expires_at' => $start->copy()->addMinutes(7),
                    'consented_at' => $start->copy()->addMinutes(6),
                    'start_sent_at' => $start->copy()->addMinutes(6),
                    'provider_ready_at' => $end->copy()->addMinutes(2),
                    'duration_seconds' => 1,
                    'available_at' => $end->copy()->addMinutes(3),
                    'provider_deleted_at' => $end->copy()->addMinutes(3),
                    'created_at' => $start->copy()->addMinutes(5),
                    'updated_at' => $end->copy()->addMinutes(3),
                ])->save();

                // Both agreements name this recording (what playback checks); the counsellor asked, then both agreed.
                foreach ([$counsellor->user, $client] as $person) {
                    SessionRecordingConsent::record($session, $person, SessionRecordingConsentDecisionEnum::agree, $recording);
                }

                // The copy-in's naming ({session}/{recording}-{random}.m4a), so the delete path finds it by its prefix.
                $path = sprintf('%d/%d-%s.m4a', $session->id, $recording->id, Str::random(32));
                $recording->forceFill(['disk' => CopyInSessionRecordingAction::DISK, 'path' => $path])->save();

                // The copy-in's due-date rule: created_at + RECORDING_RETENTION_DAYS.
                CopyInSessionRecordingAction::setDueDate($recording);

                $this->putFakeFile($path);
            });
        } catch (Throwable $exception) {
            if ($path) {
                Storage::disk(CopyInSessionRecordingAction::DISK)->delete($path);
            }

            throw $exception;
        }
    }

    private function putFakeFile(string $path): void
    {
        Storage::disk(CopyInSessionRecordingAction::DISK)->put($path, file_get_contents(resource_path(self::FAKE_FILE)));
    }
}

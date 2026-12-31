<?php

namespace Database\Seeders;

use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\Profession;
use App\Models\Session;
use App\Models\SessionEndReview;
use App\Models\Therapy;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// SCRUM-587 + SCRUM-558 (M6): demo data for administrators who are clients, and for session ends nobody confirms.
// Uses accounts DatabaseSeeder already made (passwords: "password"); writes rows directly, so no email or notice goes out.
// SCRUM-587 -- an administrator in therapy:
// - suspension_demo_normal_admin (a normal administrator) is the client of "Admin Client Demo Therapy" with
//   admin_client_demo_counsellor (Dr. Abena AdminClient, made here, verified), active. Its "Admin Client Demo: held
//   session" was held a week ago; "Admin Client Demo: disputed end" waits for its end (asked for by the counsellor
//   80 hours ago) with an open review the administrator raised as a client. They can't see or decide it in "Sessions
//   awaiting a decision", nor act on their counsellor in the admin area; suspension_demo_admin (super, uninvolved) can.
// SCRUM-558 -- in video_call_demo_client's "Video Call Demo Therapy" (counsellor video_call_demo_counsellor), sessions
// whose end the counsellor asked for and the client hasn't confirmed:
// - "Session End Demo: waiting 60 hours" -- asked for 60 hours ago: a deadline 12 hours away, its reminder due on the
//   next hourly run;
// - "Session End Demo: past its deadline" -- asked for 76 hours ago: the next run confirms it automatically;
// - "Session End Demo: disputed" -- asked for 30 hours ago, with an open review the client raised (their note below);
// - "Session End Demo: waiting since before" -- no request time, ended 10 days ago: the next run sends it to review
//   (backlog).
// Local and CI (testing) only. Each session is found by name in its therapy: running this again makes a fresh one only
// when the last one by that name has moved on (confirmed, decided, reviewed), so the demo can be tried again; the held
// session and the counsellor are made only if missing. Skipped when an account it needs is missing.
class AdminClientAndSessionEndDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const ADMIN_CLIENT = 'suspension_demo_normal_admin';

    public const COUNSELLOR = 'admin_client_demo_counsellor';

    public const ADMIN_THERAPY = 'Admin Client Demo Therapy';

    public const ADMIN_HELD = 'Admin Client Demo: held session';

    public const ADMIN_DISPUTED = 'Admin Client Demo: disputed end';

    public const ADMIN_NOTE = 'I was in the waiting room for the whole hour but the counsellor never joined, so this session should not count.';

    public const CLIENT = 'video_call_demo_client';

    public const THERAPY = 'Video Call Demo Therapy';

    public const WAITING = 'Session End Demo: waiting 60 hours';

    public const PAST_DEADLINE = 'Session End Demo: past its deadline';

    public const DISPUTED = 'Session End Demo: disputed';

    public const BACKLOG = 'Session End Demo: waiting since before';

    public const NOTE = 'The call dropped after ten minutes and we never got back in, so most of this session did not happen.';

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        DB::transaction(function () {
            $this->adminAsClient();
            $this->sessionEnds();
        });
    }

    private function adminAsClient(): void
    {
        $admin = User::query()->where('username', self::ADMIN_CLIENT)->first();
        if (! $admin) {
            return;
        }

        $counsellor = $this->counsellor();
        $therapy = Therapy::query()->where('name', self::ADMIN_THERAPY)
            ->where('addedby_type', $admin->getMorphClass())->where('addedby_id', $admin->id)->first()
            ?? $admin->addedTherapies()->create([
                'name' => self::ADMIN_THERAPY,
                'background_story' => 'Seeded therapy of an administrator who is also a client (SCRUM-587).',
                'counsellor_id' => $counsellor->id,
                'session_type' => 'ONCE',
                'payment_type' => 'FREE',
                'allow_in_person' => false,
                'anonymous' => false,
                'public' => false,
                'client_was_minor_at_creation' => false,
                'status' => TherapyStatusEnum::in_session->value,
            ]);

        if (! Session::query()->whereMorphedTo('for', $therapy)->where('name', self::ADMIN_HELD)->exists()) {
            $this->session($counsellor, $therapy, self::ADMIN_HELD, now()->subDays(7), [
                'status' => SessionStatusEnum::held->value, 'ended_at' => now()->subDays(7)->addHour(),
            ]);
        }

        $this->disputed($counsellor, $therapy, self::ADMIN_DISPUTED, 80, $admin, self::ADMIN_NOTE);
    }

    private function sessionEnds(): void
    {
        $client = User::query()->where('username', self::CLIENT)->first();
        $therapy = $client ? Therapy::query()->where('name', self::THERAPY)
            ->where('addedby_type', $client->getMorphClass())->where('addedby_id', $client->id)->first() : null;
        $counsellor = $therapy?->counsellor;
        if (! $therapy || ! $counsellor) {
            return;
        }

        $this->waiting($counsellor, $therapy, self::WAITING, 60);
        $this->waiting($counsellor, $therapy, self::PAST_DEADLINE, 76);
        $this->disputed($counsellor, $therapy, self::DISPUTED, 30, $client, self::NOTE);

        // Waiting since before end_requested_at existed: no request time, ended 10 days ago.
        if (! $this->stillWaiting($therapy, self::BACKLOG)) {
            $this->session($counsellor, $therapy, self::BACKLOG, now()->subDays(10), [
                'status' => SessionStatusEnum::held_confirmation->value, 'end_requested_at' => null,
            ]);
        }
    }

    // A session whose end the counsellor asked for $hoursAgo hours ago (an hour after it ended), unless the last one
    // by that name still waits.
    private function waiting(Counsellor $counsellor, Therapy $therapy, string $name, int $hoursAgo): ?Session
    {
        if ($this->stillWaiting($therapy, $name)) {
            return null;
        }

        return $this->session($counsellor, $therapy, $name, now()->subHours($hoursAgo + 2), [
            'status' => SessionStatusEnum::held_confirmation->value, 'end_requested_at' => now()->subHours($hoursAgo),
        ]);
    }

    // As waiting(), with an open review the client raised -- unless the last one by that name still has its open review.
    private function disputed(Counsellor $counsellor, Therapy $therapy, string $name, int $hoursAgo, User $client, string $note): void
    {
        $last = Session::query()->whereMorphedTo('for', $therapy)->where('name', $name)->latest('id')->first();
        if ($last && $last->status === SessionStatusEnum::held_confirmation->value && $last->endReviews()->open()->exists()) {
            return;
        }

        $session = $this->session($counsellor, $therapy, $name, now()->subHours($hoursAgo + 2), [
            'status' => SessionStatusEnum::held_confirmation->value, 'end_requested_at' => now()->subHours($hoursAgo),
        ]);

        $review = new SessionEndReview(['session_id' => $session->id, 'reason' => SessionEndReviewReasonEnum::disputed->value, 'note' => $note]);
        $review->raisedBy()->associate($client);
        $review->save();
        $review->forceFill(['created_at' => now()->subHours($hoursAgo - 4)])->save();
    }

    private function stillWaiting(Therapy $therapy, string $name): bool
    {
        $last = Session::query()->whereMorphedTo('for', $therapy)->where('name', $name)->latest('id')->first();

        return $last && $last->status === SessionStatusEnum::held_confirmation->value && ! $last->endReviews()->exists();
    }

    // An hour-long online session from $start, made by the counsellor, with the counsellor as whoever last changed it
    // (the one who asked for its end).
    private function session(Counsellor $counsellor, Therapy $therapy, string $name, CarbonInterface $start, array $attributes): Session
    {
        $session = $counsellor->addedSessions()->make([
            'name' => $name,
            'about' => 'Seeded for trying session end confirmation (SCRUM-558).',
            'start_time' => $start,
            'end_time' => $start->copy()->addHour(),
            'type' => SessionTypeEnum::online->value,
            'payment_type' => 'FREE',
            ...$attributes,
        ]);
        $session->for()->associate($therapy);
        $session->updatedby()->associate($counsellor);
        $session->save();

        return $session;
    }

    private function counsellor(): Counsellor
    {
        $user = User::query()->where('username', self::COUNSELLOR)->first() ?? User::factory()->create([
            'firstName' => 'Abena', 'lastName' => 'AdminClient', 'username' => self::COUNSELLOR,
            'email' => 'admin.client.demo.counsellor@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears(44)->toDateString(), 'country' => 'Ghana',
        ]);

        if ($user->counsellor) {
            return $user->counsellor;
        }

        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. Abena AdminClient',
            'about' => 'Seeded counsellor of an administrator who is also a client (SCRUM-587).',
            'email' => $user->email,
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            'profession_id' => Profession::query()->orderBy('id')->value('id'),
            'contact_visible' => true,
        ]);
        $counsellor->forceFill(['verified_at' => now()->subMonths(3), 'verification_expires_at' => now()->addMonths(9)])->save();

        return $counsellor;
    }
}

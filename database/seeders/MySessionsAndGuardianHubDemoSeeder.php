<?php

namespace Database\Seeders;

use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Profession;
use App\Models\Request;
use App\Models\Therapy;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// SCRUM-524: "My sessions" (/my-sessions) and the guardian hub (/guardian/wards). Passwords: "password".
// - my_sessions_demo_client (adult): client of "My Sessions Demo Therapy" and of "My Sessions Demo Anonymous Therapy"
//   (anonymous), member of "My Sessions Demo Group" -- upcoming sessions across all three (later today, tomorrow, in 3,
//   7 and 14 days) plus a held one yesterday that is NOT listed.
// - guardian_hub_demo_guardian (adult): guardian of guardian_hub_demo_ward (15), who is in "Guardian Hub Demo Ward
//   Therapy" and a member of "Guardian Hub Demo Ward Group" (its video consent button). Waiting for the guardian's
//   answer: the ward's date-of-birth change, and guardian_hub_demo_asking_minor (14) asking them to be their guardian.
// - my_sessions_demo_counsellor (Dr. My Sessions Counsellor): the counsellor of all of it.
// Times are relative to seeding. Safe to run again: skipped once my_sessions_demo_client exists.
class MySessionsAndGuardianHubDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const CLIENT = 'my_sessions_demo_client';

    public const GUARDIAN = 'guardian_hub_demo_guardian';

    public const WARD = 'guardian_hub_demo_ward';

    public const ASKING_MINOR = 'guardian_hub_demo_asking_minor';

    public function run(): void
    {
        if ($this->refusedHere() || User::query()->where('username', self::CLIENT)->exists()) {
            return;
        }

        DB::transaction(function () {
            $counsellor = $this->counsellor();
            $this->mySessions($counsellor);
            $this->guardianHub($counsellor);
        });
    }

    private function mySessions(Counsellor $counsellor): void
    {
        $client = $this->person(self::CLIENT, 'MySessions', 'Client', 30);

        $therapy = $this->therapy($client, $counsellor, 'My Sessions Demo Therapy', anonymous: false);
        $this->session($counsellor, $therapy, 'My Sessions -- later today', now()->addHours(2));
        $this->session($counsellor, $therapy, 'My Sessions -- tomorrow', now()->addDay()->setTime(10, 0));
        $this->session($counsellor, $therapy, 'My Sessions -- in two weeks', now()->addDays(14)->setTime(16, 0));
        $this->session($counsellor, $therapy, 'My Sessions -- held yesterday (not listed)', now()->subDay()->setTime(10, 0), SessionStatusEnum::held->value);

        $anonymous = $this->therapy($client, $counsellor, 'My Sessions Demo Anonymous Therapy', anonymous: true);
        $this->session($counsellor, $anonymous, 'My Sessions -- anonymous, in 3 days', now()->addDays(3)->setTime(15, 30), type: SessionTypeEnum::in_person->value);

        $group = $this->group($counsellor, 'My Sessions Demo Group');
        $group->users()->attach($client->id, ['anonymous' => false, 'background_story' => 'Seeded member.', 'was_minor_at_join' => false]);
        $this->session($counsellor, $group, 'My Sessions -- group, in a week', now()->addDays(7)->setTime(18, 0));
    }

    private function guardianHub(Counsellor $counsellor): void
    {
        $guardian = $this->person(self::GUARDIAN, 'GuardianHub', 'Guardian', 42);
        $ward = $this->person(self::WARD, 'GuardianHub', 'Ward', 15);
        Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => true]);

        $therapy = $this->therapy($ward, $counsellor, 'Guardian Hub Demo Ward Therapy', anonymous: false, minor: true);
        $this->session($counsellor, $therapy, 'Guardian Hub -- ward session', now()->addDays(2)->setTime(16, 0));
        $group = $this->group($counsellor, 'Guardian Hub Demo Ward Group');
        $group->users()->attach($ward->id, ['anonymous' => false, 'background_story' => 'Seeded member.', 'was_minor_at_join' => true]);

        // The ward's date-of-birth change, waiting on any of their guardians.
        $dobChange = new Request([
            'type' => RequestTypeEnum::dobChange->value,
            'status' => RequestStatusEnum::pending->value,
            'data' => ['newDob' => now()->subYears(19)->toDateString(), 'priorDob' => $ward->dob->toDateString()],
        ]);
        $dobChange->from()->associate($ward);
        $dobChange->for()->associate($ward);
        $dobChange->to()->associate($guardian);
        $dobChange->save();

        // Someone asking them to be their guardian.
        $asking = $this->person(self::ASKING_MINOR, 'GuardianHub', 'AskingMinor', 14);
        $guardianship = new Request(['type' => RequestTypeEnum::guardianship->value, 'status' => RequestStatusEnum::pending->value, 'data' => []]);
        $guardianship->from()->associate($asking);
        $guardianship->for()->associate($asking);
        $guardianship->to()->associate($guardian);
        $guardianship->save();
    }

    private function therapy(User $client, Counsellor $counsellor, string $name, bool $anonymous, bool $minor = false): Therapy
    {
        return $client->addedTherapies()->create([
            'name' => $name,
            'background_story' => 'Seeded therapy for trying "My sessions" and the guardian hub (SCRUM-524).',
            'counsellor_id' => $counsellor->id,
            'session_type' => 'ONCE',
            'payment_type' => 'FREE',
            'allow_in_person' => true,
            'anonymous' => $anonymous,
            'public' => false,
            'client_was_minor_at_creation' => $minor,
            'status' => TherapyStatusEnum::in_session->value,
        ]);
    }

    private function group(Counsellor $counsellor, string $name): GroupTherapy
    {
        $group = $counsellor->addedGroupTherapies()->create([
            'name' => $name,
            'about' => 'Seeded group for trying "My sessions" and the guardian hub (SCRUM-524).',
            'session_type' => 'ONCE',
            'payment_type' => 'FREE',
            'max_users' => 10,
            'allow_anyone' => false,
            'allow_in_person' => false,
            'anonymous' => false,
            'public' => false,
            'status' => TherapyStatusEnum::in_session->value,
        ]);
        $group->counsellors()->attach($counsellor->id, ['state' => 'ACTIVE', 'role' => 'NORMAL']);

        return $group;
    }

    private function session(Counsellor $counsellor, Therapy|GroupTherapy $for, string $name, CarbonInterface $start, ?string $status = null, ?string $type = null): void
    {
        $inPerson = $type === SessionTypeEnum::in_person->value;
        $session = $counsellor->addedSessions()->make([
            'name' => $name,
            'about' => 'Seeded session (SCRUM-524).',
            'type' => $type ?? SessionTypeEnum::online->value,
            'status' => $status ?? SessionStatusEnum::pending->value,
            'payment_type' => 'FREE',
            'start_time' => $start->copy()->utc(),
            'end_time' => $start->copy()->addHour()->utc(),
            'landmark' => $inPerson ? 'Seeded meeting room' : null,
            'latitude' => $inPerson ? 5.6037 : null,
            'longitude' => $inPerson ? -0.187 : null,
        ]);
        $session->for()->associate($for);
        $session->save();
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
        $user = $this->person('my_sessions_demo_counsellor', 'MySessions', 'Counsellor', 45);
        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. My Sessions Counsellor',
            'about' => 'Seeded counsellor for trying "My sessions" and the guardian hub (SCRUM-524).',
            'email' => $user->email,
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            'profession_id' => Profession::query()->orderBy('id')->value('id'),
            'contact_visible' => true,
        ]);
        // Verified and not ended (SCRUM-31: a verified counsellor needs an end date too).
        $counsellor->forceFill(['verified_at' => now()->subMonths(2), 'verification_expires_at' => now()->addMonths(10)])->save();

        return $counsellor;
    }
}

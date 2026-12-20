<?php

namespace Database\Seeders;

use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Profession;
use App\Models\Session;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// SCRUM-539: groups for trying "the other side confirms" with several browsers. All adults; passwords: "password".
// Both groups are run by sessionside_demo_counsellor ("Dr. SessionSide Counsellor"), with the members
// sessionside_demo_ama, sessionside_demo_kofi and sessionside_demo_esi (Esi anonymous by her own membership).
// - STARTING_GROUP's STARTING_SESSION: online, PENDING, from 5 minutes before seeding to 55 after -- a member starts it;
//   the other members are not offered "Start session for you", the counsellor is.
// - ENDING_GROUP's ENDING_SESSION: online, IN_SESSION, its end 10 minutes before seeding -- a member ends it; the other
//   members are not offered "End session for you", the counsellor is.
// Running this again resets both sessions (status, times, who asked); one already held, failed or abandoned is left as
// it is and a fresh one made. Accounts and groups are found by username/name and made only if missing.
class SessionSideDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const COUNSELLOR = 'sessionside_demo_counsellor';

    public const MEMBERS = ['sessionside_demo_ama' => ['Ama', false], 'sessionside_demo_kofi' => ['Kofi', false], 'sessionside_demo_esi' => ['Esi', true]];

    public const STARTING_GROUP = 'Session Side Demo Group -- Starting';

    public const ENDING_GROUP = 'Session Side Demo Group -- Ending';

    public const STARTING_SESSION = 'Session Side Starting Session';

    public const ENDING_SESSION = 'Session Side Ending Session';

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        DB::transaction(function () {
            $counsellor = $this->counsellor();
            $members = collect(self::MEMBERS)->map(fn (array $member, string $username) => [$this->person($username, $member[0], 'SessionSide', 30), $member[1]]);

            $this->session($counsellor, $this->group($counsellor, $members, self::STARTING_GROUP), self::STARTING_SESSION,
                SessionStatusEnum::pending, now()->subMinutes(5), now()->addMinutes(55));
            $this->session($counsellor, $this->group($counsellor, $members, self::ENDING_GROUP), self::ENDING_SESSION,
                SessionStatusEnum::in_session, now()->subMinutes(70), now()->subMinutes(10));
        });
    }

    private function group(Counsellor $counsellor, $members, string $name): GroupTherapy
    {
        $group = GroupTherapy::query()->where('addedby_type', $counsellor->getMorphClass())->where('addedby_id', $counsellor->id)->where('name', $name)->first()
            ?? $counsellor->addedGroupTherapies()->create([
                'name' => $name,
                'about' => 'Seeded adults-only group for trying who confirms a session\'s start and end (SCRUM-539).',
                'session_type' => 'ONCE',
                'payment_type' => 'FREE',
                'max_users' => 10,
                'allow_anyone' => false,
                'allow_in_person' => false,
                'anonymous' => false,
                'public' => false,
                'status' => TherapyStatusEnum::in_session->value,
            ]);

        // Like CreateGroupTherapyAction, the creator counsellor is NOT added to the counsellors link table: they are the
        // group's counsellor through addedby alone (the case the code review found the page missing).
        foreach ($members as [$member, $anonymous]) {
            if (! $group->users()->whereKey($member->id)->exists()) {
                $group->users()->attach($member->id, ['anonymous' => $anonymous, 'background_story' => 'Seeded member.', 'was_minor_at_join' => false]);
            }
        }

        return $group;
    }

    private function session(Counsellor $counsellor, GroupTherapy $group, string $name, SessionStatusEnum $status, $start, $end): void
    {
        $session = Session::query()->whereMorphedTo('for', $group)->where('name', $name)->latest('id')->first();

        if (! $session || in_array($session->status, SessionStatusEnum::finished(), true)) {
            $session = $counsellor->addedSessions()->make([
                'name' => $name,
                'about' => 'Seeded online session for trying who confirms its start and end (SCRUM-539).',
                'type' => SessionTypeEnum::online->value,
                'payment_type' => 'FREE',
            ]);
            $session->for()->associate($group);
        }

        $session->forceFill([
            'status' => $status->value,
            'start_time' => $start->utc(),
            'end_time' => $end->utc(),
            'ended_at' => null,
            'updatedby_type' => null,
            'updatedby_id' => null,
            'updatedby_anonymous' => false,
        ])->save();
    }

    private function person(string $username, string $first, string $last, int $age): User
    {
        return User::query()->where('username', $username)->first() ?? User::factory()->create([
            'firstName' => $first, 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears($age)->toDateString(), 'country' => 'Ghana',
        ]);
    }

    private function counsellor(): Counsellor
    {
        $user = $this->person(self::COUNSELLOR, 'SessionSide', 'Counsellor', 44);

        if ($user->counsellor) {
            return $user->counsellor;
        }

        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. SessionSide Counsellor',
            'about' => 'Seeded counsellor for trying who confirms a session\'s start and end (SCRUM-539).',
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

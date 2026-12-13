<?php

namespace Database\Seeders;

use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Profession;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// SCRUM-521 (UI-12): a counsellor calendar with something on it -- the phone agenda (several sessions on one day,
// individual and group, past and upcoming) and the week/month grids. All adults; passwords: "password".
// - `calendar_demo_counsellor` (Dr. Calendar Counsellor) counsels "Calendar Demo Therapy" (client
//   `calendar_demo_client`) and runs "Calendar Demo Group" (member `calendar_demo_member`).
// - Sessions, relative to when this runs (app time): tomorrow 09:00, 11:00 (group) and 15:00 (a long name, to see it
//   truncate); in two days 10:00; yesterday 10:00 (held) and three days ago 16:00 (group, held); in nine and in
//   twenty days 10:00 (the second usually next month, for the month view's arrows).
// Running this again moves each session back to those times (found by name, never a second copy); accounts, the
// therapy and the group are found by username/name and made only if missing.
class CalendarDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const COUNSELLOR = 'calendar_demo_counsellor';

    public const CLIENT = 'calendar_demo_client';

    public const MEMBER = 'calendar_demo_member';

    public const THERAPY = 'Calendar Demo Therapy';

    public const GROUP = 'Calendar Demo Group';

    // name => [group?, days from today, hour, minutes long]
    public const SESSIONS = [
        'Calendar Demo: Morning check-in' => [false, 1, 9, 50],
        'Calendar Demo: Group circle' => [true, 1, 11, 60],
        'Calendar Demo: A session with a deliberately long name to see how the calendar truncates it' => [false, 1, 15, 50],
        'Calendar Demo: Follow-up' => [false, 2, 10, 50],
        'Calendar Demo: Yesterday\'s session' => [false, -1, 10, 50],
        'Calendar Demo: Past group circle' => [true, -3, 16, 60],
        'Calendar Demo: Next week' => [false, 9, 10, 50],
        'Calendar Demo: Later on' => [true, 20, 10, 60],
    ];

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        DB::transaction(function () {
            [$counsellor, $therapy, $group] = $this->accountsAndTherapies();

            foreach (self::SESSIONS as $name => [$inGroup, $days, $hour, $minutes]) {
                $this->ensureSession($counsellor, $inGroup ? $group : $therapy, $name, now()->addDays($days)->setTime($hour, 0), $minutes);
            }
        });
    }

    /** @return array{Counsellor, Therapy, GroupTherapy} */
    private function accountsAndTherapies(): array
    {
        $counsellor = $this->counsellor();
        $client = $this->person(self::CLIENT, 'Calendar', 'Client', 34);

        $therapy = Therapy::query()->where('counsellor_id', $counsellor->id)->where('name', self::THERAPY)->first()
            ?? $client->addedTherapies()->create([
                'name' => self::THERAPY,
                'background_story' => 'Seeded 1:1 therapy with sessions across the week, for trying the counsellor calendar (SCRUM-521).',
                'counsellor_id' => $counsellor->id,
                'session_type' => 'PERIODIC',
                'payment_type' => 'FREE',
                'allow_in_person' => false,
                'anonymous' => false,
                'public' => false,
                'client_was_minor_at_creation' => false,
                'status' => TherapyStatusEnum::in_session->value,
            ]);

        $group = GroupTherapy::query()->where('addedby_type', $counsellor->getMorphClass())->where('addedby_id', $counsellor->id)->where('name', self::GROUP)->first()
            ?? $counsellor->addedGroupTherapies()->create([
                'name' => self::GROUP,
                'about' => 'Seeded adults-only group with sessions across the month, for trying the counsellor calendar (SCRUM-521).',
                'session_type' => 'PERIODIC',
                'payment_type' => 'FREE',
                'max_users' => 10,
                'allow_anyone' => false,
                'allow_in_person' => false,
                'anonymous' => false,
                'public' => false,
                'status' => TherapyStatusEnum::in_session->value,
            ]);

        if (! $group->counsellors()->whereKey($counsellor->id)->exists()) {
            $group->counsellors()->attach($counsellor->id, ['state' => 'ACTIVE', 'role' => 'NORMAL']);
        }

        $member = $this->person(self::MEMBER, 'Calendar', 'Member', 29);
        if (! $group->users()->whereKey($member->id)->exists()) {
            $group->users()->attach($member->id, ['anonymous' => false, 'background_story' => 'Seeded member.', 'was_minor_at_join' => false]);
        }

        return [$counsellor, $therapy, $group];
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
        $user = $this->person(self::COUNSELLOR, 'Calendar', 'Counsellor', 44);

        if ($user->counsellor) {
            return $user->counsellor;
        }

        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. Calendar Counsellor',
            'about' => 'Seeded counsellor for trying the counsellor calendar (SCRUM-521).',
            'email' => $user->email,
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            'profession_id' => Profession::query()->orderBy('id')->value('id'),
            'contact_visible' => true,
        ]);
        $counsellor->forceFill(['verified_at' => now()->subMonths(2), 'verification_expires_at' => now()->addMonths(10)])->save();

        return $counsellor;
    }

    // Found by name and moved to its time, never a second one: upcoming is pending, past is held.
    private function ensureSession(Counsellor $counsellor, Therapy|GroupTherapy $for, string $name, Carbon $start, int $minutes): void
    {
        $session = Session::query()->whereMorphedTo('for', $for)->where('name', $name)->latest('id')->first()
            ?? $counsellor->addedSessions()->make([
                'name' => $name,
                'about' => 'Seeded session for trying the counsellor calendar (SCRUM-521).',
                'type' => SessionTypeEnum::online->value,
                'payment_type' => 'FREE',
            ]);

        $end = $start->copy()->addMinutes($minutes);
        $past = $end->isPast();

        $session->forceFill([
            'status' => $past ? SessionStatusEnum::held->value : SessionStatusEnum::pending->value,
            'ended_at' => $past ? $end->copy()->utc() : null,
            'start_time' => $start->copy()->utc(),
            'end_time' => $end->utc(),
        ]);
        $session->for()->associate($for);
        $session->save();
    }
}

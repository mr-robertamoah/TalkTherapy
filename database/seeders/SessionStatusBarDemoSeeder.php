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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// SCRUM-514: live sessions for trying the session status bar (therapy page, chat page) with two browsers. All adults;
// passwords: "password".
// - "Status Bar Demo Therapy": a 1:1, ANONYMOUS therapy -- client `status_bar_client`, counsellor
//   `status_bar_counsellor` (Dr. Status Bar Counsellor) -- with "Status Bar Live Session": online, in progress.
// - "Status Bar Demo Group": created by Dr. Status Bar Counsellor, not anonymous, members `status_bar_ama`,
//   `status_bar_kofi` and `status_bar_anon` (anonymous by their own membership, so others see only the masked label),
//   with "Status Bar Live Group Session": online, in progress.
// Each live session runs from 10 minutes before seeding to 50 minutes after. Running this again tops them up: a live
// session that is no longer in progress or is past its end is marked held and a fresh one made. Accounts, the therapy
// and the group are found by username/name and made only if missing.
// SCRUM-518: "Status Bar Later Session" in the therapy -- online, pending, two hours after seeding -- so the counsellor
// dashboard's Today block shows an "Open" next to the live sessions' "Join" (under "Later this week" when seeded after
// 22:00). Running this again moves it back to two hours from then if it has started.
class SessionStatusBarDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const COUNSELLOR = 'status_bar_counsellor';

    public const CLIENT = 'status_bar_client';

    public const MEMBERS = ['status_bar_ama' => ['Ama', false], 'status_bar_kofi' => ['Kofi', false], 'status_bar_anon' => ['Esi', true]];

    public const THERAPY = 'Status Bar Demo Therapy';

    public const GROUP = 'Status Bar Demo Group';

    public const SESSION = 'Status Bar Live Session';

    public const GROUP_SESSION = 'Status Bar Live Group Session';

    public const LATER_SESSION = 'Status Bar Later Session';

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        [$counsellor, $therapy, $group] = DB::transaction(fn () => $this->accountsAndTherapies());

        $this->ensureLiveSession($counsellor, $therapy, self::SESSION);
        $this->ensureLiveSession($counsellor, $group, self::GROUP_SESSION);
        $this->ensureLaterSession($counsellor, $therapy);
    }

    // Each account, the therapy and the group are looked up first and made only if missing (security INFO-2), so a
    // partly seeded set -- or one QA changed -- never fails on a duplicate username.
    /** @return array{Counsellor, Therapy, GroupTherapy} */
    private function accountsAndTherapies(): array
    {
        $counsellor = $this->counsellor();
        $client = $this->person(self::CLIENT, 'StatusBar', 'Client', 31);

        $therapy = Therapy::query()->where('counsellor_id', $counsellor->id)->where('name', self::THERAPY)->first()
            ?? $client->addedTherapies()->create([
                'name' => self::THERAPY,
                'background_story' => 'Seeded anonymous 1:1 therapy with a live online session, for trying the session status bar (SCRUM-514).',
                'counsellor_id' => $counsellor->id,
                'session_type' => 'ONCE',
                'payment_type' => 'FREE',
                'allow_in_person' => false,
                'anonymous' => true,
                'public' => false,
                'client_was_minor_at_creation' => false,
                'status' => TherapyStatusEnum::in_session->value,
            ]);

        $group = GroupTherapy::query()->where('addedby_type', $counsellor->getMorphClass())->where('addedby_id', $counsellor->id)->where('name', self::GROUP)->first()
            ?? $counsellor->addedGroupTherapies()->create([
                'name' => self::GROUP,
                'about' => 'Seeded adults-only group with a live online session, for trying the session status bar (SCRUM-514).',
                'session_type' => 'ONCE',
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

        foreach (self::MEMBERS as $username => [$first, $anonymous]) {
            $member = $this->person($username, $first, 'StatusBar', 29);
            if (! $group->users()->whereKey($member->id)->exists()) {
                $group->users()->attach($member->id, ['anonymous' => $anonymous, 'background_story' => 'Seeded member.', 'was_minor_at_join' => false]);
            }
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
        $user = $this->person(self::COUNSELLOR, 'StatusBar', 'Counsellor', 45);

        if ($user->counsellor) {
            return $user->counsellor;
        }

        $counsellor = $user->counsellor()->create([
            'name' => 'Dr. Status Bar Counsellor',
            'about' => 'Seeded counsellor for trying the session status bar (SCRUM-514).',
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

    private function ensureLiveSession(Counsellor $counsellor, Therapy|GroupTherapy $for, string $name): void
    {
        $live = Session::query()->whereMorphedTo('for', $for)->where('name', $name)->latest('id')->first();

        if ($live && $live->status === SessionStatusEnum::in_session->value && $live->end_time->isFuture()) {
            return;
        }

        DB::transaction(function () use ($live, $counsellor, $for, $name) {
            // The old one is over (also when QA moved its times or status by hand): held, so it is no longer active.
            if ($live && ! in_array($live->status, SessionStatusEnum::finished(), true)) {
                $live->forceFill(['status' => SessionStatusEnum::held->value, 'ended_at' => now()])->save();
            }

            $session = $counsellor->addedSessions()->make([
                'name' => $name,
                'about' => 'Seeded live online session for trying the session status bar (SCRUM-514).',
                'type' => SessionTypeEnum::online->value,
                'status' => SessionStatusEnum::in_session->value,
                'payment_type' => 'FREE',
                'start_time' => now()->subMinutes(10)->utc(),
                'end_time' => now()->addMinutes(50)->utc(),
            ]);
            $session->for()->associate($for);
            $session->save();
        });
    }

    // SCRUM-518: a session later today that isn't due yet -- found by name and moved, never a second one.
    private function ensureLaterSession(Counsellor $counsellor, Therapy $therapy): void
    {
        $later = Session::query()->whereMorphedTo('for', $therapy)->where('name', self::LATER_SESSION)->latest('id')->first();

        if ($later && $later->status === SessionStatusEnum::pending->value && $later->start_time->isFuture()) {
            return;
        }

        $later ??= $counsellor->addedSessions()->make([
            'name' => self::LATER_SESSION,
            'about' => 'Seeded online session later today, for trying the counsellor dashboard\'s Today block (SCRUM-518).',
            'type' => SessionTypeEnum::online->value,
            'payment_type' => 'FREE',
        ]);
        $later->forceFill([
            'status' => SessionStatusEnum::pending->value,
            'ended_at' => null,
            'start_time' => now()->addHours(2)->utc(),
            'end_time' => now()->addHours(3)->utc(),
        ]);
        $later->for()->associate($therapy);
        $later->save();
    }
}

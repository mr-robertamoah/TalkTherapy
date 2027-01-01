<?php

namespace Database\Seeders;

use App\Models\TermsAcceptance;
use App\Models\User;
use App\Support\TermsOfService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

// SCRUM-586: every other demo account has agreed to the current Terms of service (UserFactory records it, as signing up
// does), so local QA isn't stopped by the question. These two haven't, to see it. Password "password"; each made once.
// - terms_pending_demo: never agreed -- "We've published our Terms of service".
// - terms_outdated_demo: agreed to an earlier version (OUTDATED_VERSION), 30 days ago -- "We've updated our Terms of
//   service"; "What we hold about you" lists both once they agree.
class TermsOfServiceDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const OUTDATED_VERSION = '0-demo';

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        $this->person('terms_pending_demo', 'Pending');

        $outdated = $this->person('terms_outdated_demo', 'Outdated');
        if ($outdated && TermsOfService::version() !== self::OUTDATED_VERSION) {
            TermsAcceptance::query()->create([
                'user_id' => $outdated->id,
                'version' => self::OUTDATED_VERSION,
                'accepted_at' => now()->subDays(30),
            ]);
        }
    }

    private function person(string $username, string $lastName): ?User
    {
        if (User::query()->withTrashed()->where('username', $username)->exists()) {
            return null;
        }

        return User::factory()->adult()->withoutAcceptedTerms()->create([
            'firstName' => 'Terms',
            'lastName' => $lastName,
            'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'email_verified_at' => now(),
            'password' => Hash::make('password'),
        ]);
    }
}

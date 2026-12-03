<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

// SCRUM-486 (TT-9.3h groundwork, SCRUM-53): two accounts whose saved display language isn't English -- Twi and French.
// Password "password", email verified. Their language only applies where it is enabled (ENABLED_LOCALES=en,tw,fr):
// with the default (`en`) both see English, and their emails are English too. Each skipped once it exists.
// - locale_twi_demo (Kofi Twi): locale `tw`.
// - locale_french_demo (Claire Français): locale `fr`.
class LocaleDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        $this->person('locale_twi_demo', 'Kofi', 'Twi', 'tw');
        $this->person('locale_french_demo', 'Claire', 'Français', 'fr');
    }

    private function person(string $username, string $first, string $last, string $locale): void
    {
        if (User::query()->withTrashed()->where('username', $username)->exists()) {
            return;
        }

        $user = User::factory()->adult()->create([
            'firstName' => $first, 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com', 'email_verified_at' => now(),
            'password' => Hash::make('password'),
        ]);
        // Not fillable (SCRUM-479), so set directly.
        $user->forceFill(['locale' => $locale])->save();
    }
}

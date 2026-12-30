<?php

namespace Database\Seeders;

use App\Enums\AdminAccountSetupEventActionEnum as Event;
use App\Models\AdminAccountSetupEvent;
use App\Models\Guardianship;
use App\Models\Profession;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// SCRUM-578 (SCRUM-573 M5): something in Admin -> People -> Account setup log (super administrators only). Passwords:
// "password". As if suspension_demo_admin (a super administrator, made by DatabaseSeeder's suspension demo) had used the
// account-setup tools: created accountsetup_demo_user's account and sent its invite again, made
// accountsetup_demo_counsellor ("Dr. AccountSetup Counsellor") a verified counsellor, and linked accountsetup_demo_guardian
// as the guardian of accountsetup_demo_child (14, date of birth set and verified) -- one log row each, oldest first, one
// with a long reason (to try "Show all"). The log is append-only (no update or delete, a database trigger), so this
// adds nothing once its people exist. The accounts are ordinary, signed-in-able demo accounts (no pending invite).
class AccountSetupLogDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const ADMIN = 'suspension_demo_admin';

    public const USER = 'accountsetup_demo_user';

    public const COUNSELLOR = 'accountsetup_demo_counsellor';

    public const GUARDIAN = 'accountsetup_demo_guardian';

    public const CHILD = 'accountsetup_demo_child';

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        $admin = User::query()->where('username', self::ADMIN)->first();

        if (! $admin?->isSuperAdmin() || User::withTrashed()->where('username', self::USER)->exists()) {
            return;
        }

        DB::transaction(function () use ($admin) {
            $user = $this->person(self::USER, 'Abena', 'Setup');
            $counsellorUser = $this->person(self::COUNSELLOR, 'Yaw', 'Setup');
            $guardian = $this->person(self::GUARDIAN, 'Efua', 'Setup');
            $childDob = now()->subYears(14)->subMonths(3)->toDateString();
            $child = $this->person(self::CHILD, 'Kwesi', 'Setup', ['dob' => $childDob, 'dob_verified_at' => now()->subDays(2)]);

            $counsellor = $counsellorUser->counsellor()->create([
                'name' => 'Dr. AccountSetup Counsellor', 'about' => 'Seeded counsellor made by a super administrator (SCRUM-578).',
                'email' => $counsellorUser->email, 'email_verified_at' => now(), 'profession_id' => Profession::query()->value('id'),
                'contact_visible' => true,
            ]);
            $counsellor->forceFill(['verified_at' => now()->subDays(3), 'verification_expires_at' => now()->subDays(3)->addYear()])->save();

            $guardianship = Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $child->id, 'ward_was_minor_at_creation' => true]);

            $log = fn (Event $action, User $subject, int $daysAgo, array $details = []) => AdminAccountSetupEvent::query()->create([
                'admin_user_id' => $admin->id, 'action' => $action, 'subject_user_id' => $subject->id, 'ip' => '127.0.0.1',
                'user_agent' => 'Seeded (SCRUM-578)', 'created_at' => now()->subDays($daysAgo), ...$details,
            ]);

            $log(Event::userCreated, $user, 5, ['new_dob' => $user->dob]);
            $log(Event::inviteResent, $user, 4);
            $reason = 'Licence checked with the national board by phone; certificate on file. Seeded reason (SCRUM-578).';
            $log(Event::counsellorCreated, $counsellorUser, 3, ['counsellor_id' => $counsellor->id, 'reason' => $reason]);
            $log(Event::counsellorVerified, $counsellorUser, 3, ['counsellor_id' => $counsellor->id, 'reason' => $reason]);
            $log(Event::guardianLinked, $child, 2, [
                'related_user_id' => $guardian->id,
                'guardianship_id' => $guardianship->id,
                'reason' => 'The child\'s school counsellor referred the family, and the guardian came in with the child\'s birth '
                    .'certificate and her own ID. The date of birth on the certificate was entered and the link confirmed with '
                    .'both of them present. Seeded reason, long enough to be cut short in the list (SCRUM-578).',
                'old_dob' => null,
                'new_dob' => $childDob,
            ]);
        });
    }

    private function person(string $username, string $first, string $last, array $extra = []): User
    {
        return User::factory()->adult()->create([
            'username' => $username, 'firstName' => $first, 'lastName' => $last, 'password' => Hash::make('password'),
            'email' => str_replace('_', '.', $username).'@example.com', 'email_verified_at' => now(), 'country' => 'Ghana',
            ...$extra,
        ]);
    }
}

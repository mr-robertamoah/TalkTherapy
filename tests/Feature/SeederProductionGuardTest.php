<?php

use App\Models\SessionRecording;
use App\Models\User;
use Database\Seeders\AdminListPagingDemoSeeder;
use Database\Seeders\CounsellorSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\GoogleSignInSeeder;
use Database\Seeders\GuardianPaysForWardDemoSeeder;
use Database\Seeders\LocaleDemoSeeder;
use Database\Seeders\NotificationCenterSeeder;
use Database\Seeders\OrganizationLifecycleDemoSeeder;
use Database\Seeders\OrganizationPayoutAccountDemoSeeder;
use Database\Seeders\OrganizationPayoutDemoSeeder;
use Database\Seeders\OrganizationRevenueShareSplitDemoSeeder;
use Database\Seeders\PaymentHistoryDemoSeeder;
use Database\Seeders\RevenueShareTermsDemoSeeder;
use Database\Seeders\SessionRecordingDemoSeeder;
use Database\Seeders\SessionSideDemoSeeder;
use Database\Seeders\SessionStatusBarDemoSeeder;
use Database\Seeders\StuckRefundDemoSeeder;
use Database\Seeders\YourDataSeeder;
use Illuminate\Support\Facades\Storage;

// SCRUM-429: demo seeders never run outside local and testing by accident.

function spgForget(): void
{
    putenv('ALLOW_DEMO_SEED');
    unset($_SERVER['ALLOW_DEMO_SEED'], $_ENV['ALLOW_DEMO_SEED']);
}

test('seeding refuses anywhere but local and testing, and creates nobody', function (string $environment, string $seeder) {
    spgForget();
    app()->detectEnvironment(fn () => $environment);
    Storage::fake('session_recordings');

    $this->artisan('db:seed', ['--class' => $seeder, '--force' => true])
        ->expectsOutputToContain('Not seeding: APP_ENV is '.$environment)
        ->assertSuccessful();

    // SCRUM-494 (security L5): no recording rows and no recording files either.
    expect(User::query()->count())->toBe(0)
        ->and(SessionRecording::query()->count())->toBe(0)
        ->and(Storage::disk('session_recordings')->allFiles())->toBe([]);
})->with([
    ['production', DatabaseSeeder::class],
    ['staging', DatabaseSeeder::class],
    ['production', CounsellorSeeder::class],
    ['production', NotificationCenterSeeder::class],
    ['production', YourDataSeeder::class],
    ['production', GoogleSignInSeeder::class],
    ['production', LocaleDemoSeeder::class],
    ['production', SessionRecordingDemoSeeder::class],
    ['production', SessionStatusBarDemoSeeder::class],
    ['production', OrganizationLifecycleDemoSeeder::class],
    ['production', PaymentHistoryDemoSeeder::class],
    ['production', RevenueShareTermsDemoSeeder::class],
    ['production', OrganizationRevenueShareSplitDemoSeeder::class],
    ['production', OrganizationPayoutAccountDemoSeeder::class],
    ['production', OrganizationPayoutDemoSeeder::class],
    ['production', AdminListPagingDemoSeeder::class],
    ['production', SessionSideDemoSeeder::class],
    ['production', StuckRefundDemoSeeder::class],
    'the guardian-pays demo (SCRUM-623)' => ['production', GuardianPaysForWardDemoSeeder::class],
]);

test('the override works outside production, but never in production', function () {
    spgForget();
    putenv('ALLOW_DEMO_SEED=true');
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('db:seed', ['--class' => CounsellorSeeder::class, '--force' => true])->expectsOutputToContain('Not seeding');
    expect(User::query()->count())->toBe(0);

    spgForget();
});

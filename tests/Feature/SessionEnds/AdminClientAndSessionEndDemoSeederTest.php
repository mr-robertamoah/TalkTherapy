<?php

use App\Actions\SessionEnd\AutoConfirmSessionEndsAction;
use App\Enums\AdministratorTypeEnum;
use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Session;
use App\Models\SessionEndReview;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminAuthority;
use Database\Seeders\AdminClientAndSessionEndDemoSeeder as Seed;
use Illuminate\Support\Facades\Notification;

// SCRUM-587 + SCRUM-558 (M6): the local demo seed -- an administrator who is a client with a disputed end they can't
// decide, and sessions whose end waits in different states. Helpers are file-local and acsd-prefixed (--parallel).

beforeEach(fn () => Notification::fake());

// The accounts DatabaseSeeder makes that the seeder uses: [normal admin, super admin, client, video therapy].
function acsdAccounts(): array
{
    $admin = User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::normal->value]))->create(['username' => Seed::ADMIN_CLIENT]);
    $super = User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(['username' => 'suspension_demo_admin']);
    $client = User::factory()->adult()->create(['username' => Seed::CLIENT]);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create(['name' => Seed::THERAPY, 'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'payment_type' => 'FREE', 'status' => TherapyStatusEnum::in_session->value]);

    return [$admin->fresh(), $super->fresh(), $client, $therapy];
}

function acsdSession(string $name): Session
{
    return Session::query()->where('name', $name)->latest('id')->firstOrFail();
}

test('seeds the administrator\'s own therapy and the waiting sessions, once', function () {
    [$admin, $super] = acsdAccounts();

    $this->seed(Seed::class);
    $count = [Session::query()->count(), SessionEndReview::query()->count()];

    $therapy = Therapy::query()->where('name', Seed::ADMIN_THERAPY)->sole();
    expect($therapy->addedby->is($admin))->toBeTrue()
        ->and($therapy->counsellor->user->username)->toBe(Seed::COUNSELLOR)
        ->and($therapy->counsellor->verified_at)->not->toBeNull()
        ->and(acsdSession(Seed::ADMIN_HELD)->status)->toBe(SessionStatusEnum::held->value)
        ->and($count)->toBe([6, 2]);

    // The administrator is the client: not theirs to decide, nor their counsellor to act on. The super admin can.
    $review = acsdSession(Seed::ADMIN_DISPUTED)->endReviews()->open()->sole();
    expect($review->raisedBy->is($admin))->toBeTrue()
        ->and($review->note)->toBe(Seed::ADMIN_NOTE)
        ->and($review->isForAdmin($admin))->toBeFalse()
        ->and($review->isForAdmin($super))->toBeTrue()
        ->and(AdminAuthority::overCounsellor($admin, $therapy->counsellor))->toBeFalse()
        ->and(AdminAuthority::overCounsellor($super, $therapy->counsellor))->toBeTrue();

    $this->seed(Seed::class);
    expect([Session::query()->count(), SessionEndReview::query()->count()])->toBe($count);
    Notification::assertNothingSent();
});

test('the hourly run does what the docs say to each seeded session; seeding again tops them up', function () {
    acsdAccounts();
    $this->seed(Seed::class);

    $waiting = acsdSession(Seed::WAITING);
    expect($waiting->endDeadline()->diffInHours(now()->addHours(12), true))->toBeLessThan(1);

    AutoConfirmSessionEndsAction::new()->execute();

    expect(acsdSession(Seed::WAITING))->status->toBe(SessionStatusEnum::held_confirmation->value)->end_reminded_at->not->toBeNull()
        ->and(acsdSession(Seed::PAST_DEADLINE))->status->toBe(SessionStatusEnum::held->value)->end_auto_confirmed_at->not->toBeNull()
        ->and(acsdSession(Seed::DISPUTED))->status->toBe(SessionStatusEnum::held_confirmation->value)
        ->and(acsdSession(Seed::DISPUTED)->endReviews()->open()->sole()->note)->toBe(Seed::NOTE)
        ->and(acsdSession(Seed::BACKLOG)->endReviews()->open()->sole()->reason)->toBe(SessionEndReviewReasonEnum::backlog)
        ->and(acsdSession(Seed::ADMIN_DISPUTED)->status)->toBe(SessionStatusEnum::held_confirmation->value);

    // Again: a fresh "past its deadline" and "waiting since before"; the rest still wait as they were.
    $before = Session::query()->count();
    $this->seed(Seed::class);
    expect(Session::query()->count())->toBe($before + 2)
        ->and(acsdSession(Seed::PAST_DEADLINE)->status)->toBe(SessionStatusEnum::held_confirmation->value);
});

test('skips what it can\'t find instead of failing', function () {
    $this->seed(Seed::class);

    expect(Session::query()->count())->toBe(0)->and(SessionEndReview::query()->count())->toBe(0);
});

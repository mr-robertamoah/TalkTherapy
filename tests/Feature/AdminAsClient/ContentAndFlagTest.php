<?php

use App\Actions\Message\EnsureUserCanAccessTherapyContentAction;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionStatusEnum;
use App\Http\Resources\GroupTherapyResource;
use App\Http\Resources\SessionResource;
use App\Http\Resources\TherapyResource;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;

// SCRUM-587 (M2): an administrator who is a client or member is gated by their therapy's strict payment gate like anyone
// taking part (the admin read past it is only for administrators the therapy doesn't involve), and the pages learn whether the viewer acts as
// an administrator from the server (viewerActsAsAdmin), never from the account's isAdmin.

beforeEach(fn () => Notification::fake());

function aacfAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

// A private, paid-per-therapy therapy with the strict gate on, nobody has paid.
function aacfStrictTherapy(User $client): Therapy
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);

    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'public' => false,
        'payment_type' => 'PAID',
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS', 'inPersonAmount' => 120, 'strictPaymentGate' => true],
    ]);
}

function aacfSession(Therapy|GroupTherapy $for): Session
{
    return Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'addedby_type' => Counsellor::class,
        'addedby_id' => $for instanceof Therapy ? $for->counsellor_id : $for->addedby_id,
        // PAID: the gate is what these tests are about, and a FREE session is never behind it (SCRUM-597).
        'status' => SessionStatusEnum::in_session->value, 'payment_type' => 'PAID', 'type' => 'ONLINE',
        'start_time' => now()->subMinutes(5), 'end_time' => now()->addMinutes(55),
    ]);
}

function aacfAs(User $user): Request
{
    $request = Request::create('/');
    $request->setUserResolver(fn () => $user);

    return $request;
}

test('an unpaid client-admin is held at their therapy\'s strict payment gate; an uninvolved admin reads past it', function () {
    $admin = aacfAdmin();
    $therapy = aacfStrictTherapy($admin);
    $session = aacfSession($therapy);

    expect(EnsureUserCanAccessTherapyContentAction::new()->execute($therapy, $admin, $session))->toBeFalse()
        ->and(EnsureUserCanAccessTherapyContentAction::new()->execute($therapy, aacfAdmin(), $session))->toBeTrue();
});

// Wards count: a guardian-administrator has no administrator read of their ward's therapy; a member-admin is gated like
// any member; an administrator it doesn't involve reads past the gate.
test('a guardian-administrator of the client reads nothing as an administrator; a member-admin of a strict group is gated', function () {
    $admin = aacfAdmin();
    $ward = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $admin->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => false]);
    $therapy = aacfStrictTherapy($ward);

    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => false, 'payment_type' => 'PAID',
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS', 'inPersonAmount' => 120, 'strictPaymentGate' => true, 'allowFreeHistoricalAccess' => false],
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $memberAdmin = aacfAdmin();
    $group->users()->attach($memberAdmin->id, ['anonymous' => false, 'background_story' => 'x']);

    expect(EnsureUserCanAccessTherapyContentAction::new()->execute($therapy, $admin, aacfSession($therapy)))->toBeFalse()
        ->and(EnsureUserCanAccessTherapyContentAction::new()->execute($group, $memberAdmin, aacfSession($group)))->toBeFalse()
        ->and(EnsureUserCanAccessTherapyContentAction::new()->execute($group, aacfAdmin(), aacfSession($group)))->toBeTrue();
});

test('the therapy, group and session pages say whether the viewer acts as an administrator there', function () {
    $clientAdmin = aacfAdmin();
    $therapy = aacfStrictTherapy($clientAdmin);
    $session = aacfSession($therapy);

    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => false]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $memberAdmin = aacfAdmin();
    $group->users()->attach($memberAdmin->id, ['anonymous' => true, 'background_story' => 'x']);
    $groupSession = aacfSession($group);

    $flag = fn ($resource, User $viewer) => $resource->toArray(aacfAs($viewer))['viewerActsAsAdmin'];
    $outsider = aacfAdmin();
    $plain = User::factory()->adult()->create();

    expect($flag(new TherapyResource($therapy), $clientAdmin))->toBeFalse()
        ->and($flag(new SessionResource($session), $clientAdmin))->toBeFalse()
        ->and($flag(new TherapyResource($therapy), $outsider))->toBeTrue()
        ->and($flag(new SessionResource($session), $outsider))->toBeTrue()
        ->and($flag(new TherapyResource($therapy), $plain))->toBeFalse()
        ->and($flag(new GroupTherapyResource($group), $memberAdmin))->toBeFalse()
        ->and($flag(new SessionResource($groupSession), $memberAdmin))->toBeFalse()
        ->and($flag(new GroupTherapyResource($group), $outsider))->toBeTrue()
        ->and($flag(new SessionResource($groupSession), $outsider))->toBeTrue();
});

test('a guest gets viewerActsAsAdmin false', function () {
    $therapy = aacfStrictTherapy(User::factory()->adult()->create());
    $request = Request::create('/');

    expect((new SessionResource(aacfSession($therapy)))->toArray($request)['viewerActsAsAdmin'])->toBeFalse();
});

<?php

use App\Actions\EnsureAddedbyIsValidAction;
use App\Actions\Link\EnsureCanUpdateLinkAction;
use App\Actions\SafeguardingException\EnsureCanManageSafeguardingExceptionAction;
use App\Actions\Therapy\ResolveTherapyCardStateAction;
use App\Actions\User\EnsureCanUpdateGuardianshipAction;
use App\DTOs\CreateLinkDTO;
use App\DTOs\GetGuardianshipDTO;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\LinkStateEnum;
use App\Enums\LinkTypeEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\TherapyCardActionEnum;
use App\Enums\TherapyStatusEnum;
use App\Events\HelpQueueChangedEvent;
use App\Events\HelpRequestRingingEvent;
use App\Events\HelpRequestUpdatedEvent;
use App\Exceptions\AddedbyIsInvalidException;
use App\Exceptions\AdminInvolvedException;
use App\Exceptions\LinkException;
use App\Exceptions\SafeguardingExceptionRefusedException;
use App\Exceptions\UserException;
use App\Jobs\EscalateHelpRequestJob;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\HelpRequest;
use App\Models\Link;
use App\Models\Organization;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminAuthority;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use MrRobertAmoah\DTO\BaseDTO;

// SCRUM-587 (M3, the security re-review): no record "added by" someone else (F1); no admin power over a guardianship
// (F2) or a link (F3) of their own or a ward's care; never ringing their own counsellor for someone else's urgent help;
// never acting on an organisation they belong to. And an administrator without a counsellor profile gets a person's
// card on a group, like anyone (they can be a client).

beforeEach(function () {
    Notification::fake();
    config(['help.new_account_requests_per_hour' => config('help.requests_per_hour')]);
    Event::fake([HelpRequestRingingEvent::class, HelpRequestUpdatedEvent::class, HelpQueueChangedEvent::class]);
    Bus::fake([EscalateHelpRequestJob::class]);
});

function aasfAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

function aasfCounsellor(array $attributes = []): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id, ...$attributes]);
}

test('F1: an administrator adds nothing in someone else\'s name, only their own or their counsellor profile\'s', function () {
    $admin = aasfAdmin();
    $own = Counsellor::factory()->create(['user_id' => $admin->id]);
    $dto = fn ($addedby) => new class(['user' => $admin, 'addedby' => $addedby]) extends BaseDTO
    {
        public $user;

        public $addedby;

        public function __construct(array $data)
        {
            $this->user = $data['user'];
            $this->addedby = $data['addedby'];
        }
    };

    expect(fn () => EnsureAddedbyIsValidAction::new()->execute($dto(User::factory()->create())))->toThrow(AddedbyIsInvalidException::class)
        ->and(fn () => EnsureAddedbyIsValidAction::new()->execute($dto(aasfCounsellor())))->toThrow(AddedbyIsInvalidException::class);

    EnsureAddedbyIsValidAction::new()->execute($dto($admin));
    EnsureAddedbyIsValidAction::new()->execute($dto($own));
});

test('F2: no administrator removes a guardianship of their own or a ward\'s; another administrator may', function () {
    $admin = aasfAdmin();
    $ward = User::factory()->adult()->create();
    $theirs = Guardianship::query()->create(['guardian_id' => $admin->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => false]);
    $wards = Guardianship::query()->create(['guardian_id' => User::factory()->adult()->create()->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => false]);
    $check = fn (User $who, Guardianship $guardianship) => EnsureCanUpdateGuardianshipAction::new()->execute(GetGuardianshipDTO::new()->fromArray(['user' => $who, 'guardianship' => $guardianship]));

    $check($admin, $theirs); // as its guardian, as before
    expect(fn () => $check($admin, $wards))->toThrow(UserException::class);
    $check(aasfAdmin(), $wards);
});

test('F3: no administrator changes a link of their own therapy, or a ward\'s guardianship link; another may', function () {
    $admin = aasfAdmin();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $admin->id, 'counsellor_id' => aasfCounsellor()->id]);
    $creator = Counsellor::query()->findOrFail($therapy->counsellor_id);
    $ward = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $admin->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => false]);

    Link::unguard();
    $therapyLink = Link::create(['uuid' => (string) Str::uuid(), 'type' => LinkTypeEnum::therapyCounsellor->value, 'state' => LinkStateEnum::active->value, 'addedby_type' => Counsellor::class, 'addedby_id' => $creator->id, 'for_type' => Therapy::class, 'for_id' => $therapy->id]);
    $wardLink = Link::create(['uuid' => (string) Str::uuid(), 'type' => LinkTypeEnum::guardianship->value, 'state' => LinkStateEnum::active->value, 'addedby_type' => User::class, 'addedby_id' => $ward->id, 'for_type' => User::class, 'for_id' => $ward->id]);
    Link::reguard();
    $check = fn (User $who, Link $link) => EnsureCanUpdateLinkAction::new()->execute(CreateLinkDTO::new()->fromArray(['user' => $who, 'link' => $link]));

    foreach ([$therapyLink, $wardLink] as $link) {
        expect(fn () => $check($admin, $link))->toThrow(LinkException::class);
        $check(aasfAdmin(), $link);
    }
});

test('never ringing their own counsellor for someone else\'s urgent help', function () {
    $admin = aasfAdmin();
    $counsellor = aasfCounsellor(['urgent_help_available_until' => null]);
    Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $admin->id, 'counsellor_id' => $counsellor->id, 'status' => TherapyStatusEnum::in_session->value]);
    $help = HelpRequest::query()->find($this->actingAs(User::factory()->adult()->create())->postJson(route('help.requests.store'), [])->assertOk()->json('helpRequest.id'));

    $this->actingAs($admin)->postJson(route('admin.help_requests.ring_counsellor', ['helpRequest' => $help->id]), ['counsellorId' => $counsellor->id])
        ->assertForbidden()->assertJsonPath('message', __('admin.involvement.counsellor'));
    expect($help->fresh()->pulled_counsellor_id)->toBeNull();
});

test('never acting on an organisation they belong to or run', function () {
    $admin = aasfAdmin();
    $organization = Organization::factory()->create();
    $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);

    expect(fn () => AdminAuthority::refuseIfOwnOrganization($admin, $organization))->toThrow(AdminInvolvedException::class, __('admin.involvement.organisation'));
    AdminAuthority::refuseIfOwnOrganization(aasfAdmin(), $organization);

    $this->actingAs($admin)->post(route('admin.organizations.lift_billing_suspension', ['organizationId' => $organization->id]), ['reason' => 'aasf reason'])
        ->assertSessionHasErrors(['alert' => __('admin.involvement.organisation')]);
});

test('an administrator without a counsellor profile gets a person\'s card on a group: join or ask', function () {
    $admin = aasfAdmin();
    $counsellor = aasfCounsellor();
    $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => true, 'allow_anyone' => true, 'max_users' => 10, 'status' => TherapyStatusEnum::in_session->value]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $group->load('users');

    $rows = ResolveTherapyCardStateAction::new()->execute([$group], $admin);

    expect($rows[0]->viewerCard['action'])->toBe(TherapyCardActionEnum::join->value);
});

test('L3: a super administrator links no second guardian to their own ward, and decides no safeguarding exception for them', function () {
    $super = User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create();
    $ward = User::factory()->create(['dob' => now()->subYears(12)->toDateString()]);
    Guardianship::query()->create(['guardian_id' => $super->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => true]);

    $this->actingAs($super)->postJson(route('admin.account_setup.guardianships.store'), [
        'minor' => ['mode' => 'existing', 'id' => $ward->id],
        'guardian' => ['mode' => 'existing', 'id' => User::factory()->adult()->create()->id],
        'minorDob' => now()->subYears(12)->toDateString(),
        'reason' => 'aasf: a reason long enough for the form.',
    ])->assertForbidden()->assertJsonPath('message', __('admin.involvement.person'));
    expect(Guardianship::query()->where('ward_id', $ward->id)->count())->toBe(1);

    expect(fn () => EnsureCanManageSafeguardingExceptionAction::new()->execute($super, $ward))->toThrow(SafeguardingExceptionRefusedException::class, EnsureCanManageSafeguardingExceptionAction::COUNSELS_WARD);
});

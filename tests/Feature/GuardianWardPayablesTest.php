<?php

use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Message;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\Report;
use App\Models\Session;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

// SCRUM-622 (SCRUM-593 M4): GET /guardian/wards/{ward}/payables -- what the Guardian Hub offers a guardian to pay for on
// their minor ward's behalf (GetWardPayablesAction), as minimal cards (WardPayableResource). Only the ward's guardians that
// count, while the ward is a minor; only what the payment itself would accept; nothing about members, counsellors (beyond
// the label) or content. Helpers are file-local and gwp-prefixed (--parallel).

beforeEach(function () {
    Notification::fake();
    config(['services.paystack.secret_key' => 'gwp_secret', 'services.paystack.public_key' => 'pk_test_gwp', 'payments.simulated' => true]);
});

function gwpWard(array $attributes = []): User
{
    return User::factory()->create(['dob' => now()->subYears(14)->toDateString(), ...$attributes]);
}

function gwpGuardianOf(User $ward): User
{
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);

    return $guardian;
}

function gwpCounsellor(string $firstName = 'Gwpcounsellor'): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create(['firstName' => $firstName])->id]);
}

function gwpTherapy(User $client, string $per = 'PER_THERAPY', array $attributes = []): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => gwpCounsellor()->id,
        'public' => false, 'anonymous' => false, 'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'status' => 'IN_SESSION', 'max_sessions' => 5,
        'name' => 'gwp secret therapy name', 'background_story' => 'gwp secret story',
        'payment_data' => ['per' => $per, 'amount' => 150, 'currency' => 'GHS', 'inPersonAmount' => 90, 'strictPaymentGate' => true],
        ...$attributes,
    ]);
}

function gwpGroup(string $per, User ...$members): GroupTherapy
{
    $counsellor = gwpCounsellor('Gwpgroupcounsellor');
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => false, 'payment_type' => 'PAID', 'status' => 'IN_SESSION',
        'name' => 'gwp secret group name', 'about' => 'gwp secret group story',
        'payment_data' => ['per' => $per, 'amount' => 100, 'currency' => 'GHS', 'shareEqually' => true, 'strictPaymentGate' => true],
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    foreach ($members as $member) {
        $group->users()->attach($member->id, ['anonymous' => false]);
    }

    return $group;
}

function gwpSession(Therapy|GroupTherapy $owner, array $attributes = []): Session
{
    return Session::factory()->create([
        'for_type' => $owner::class, 'for_id' => $owner->id, 'addedby_type' => $owner->addedby_type, 'addedby_id' => $owner->addedby_id,
        'name' => 'gwp secret session name', 'about' => 'gwp secret session notes',
        'payment_type' => 'PAID', 'type' => 'ONLINE', 'status' => 'PENDING',
        'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour(),
        ...$attributes,
    ]);
}

function gwpPaid(User $ward, Therapy|GroupTherapy|Session $for, ?User $payer = null): Transaction
{
    return Transaction::factory()->create([
        'user_id' => $ward->id, 'payer_id' => ($payer ?? $ward)->id, 'for_type' => $for::class, 'for_id' => $for->id,
        'status' => TransactionStatusEnum::success->value, 'amount' => 100, 'currency' => 'GHS',
    ]);
}

function gwpRetainerFor(User $ward, Therapy $therapy): void
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $affiliation = OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id, 'counsellor_id' => $therapy->counsellor_id, 'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);
    OrganizationCounsellorCompensation::factory()->create(['organization_counsellor_id' => $affiliation->id]);
    $member = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $ward->id]);
    OrganizationMemberBillingConfig::factory()->create(['organization_member_id' => $member->id, 'mode' => OrganizationMemberBillingModeEnum::retainer->value]);
}

function gwpSuspend(User $user): void
{
    $report = new Report(['description' => 'gwp', 'data' => []]);
    $report->addedby()->associate(User::factory()->create());
    $report->save();
    Suspension::query()->create(['user_id' => $user->id, 'report_id' => $report->id, 'scope' => 'account', 'starts_at' => now()->subMinute(), 'public_reason' => 'For the test.']);
}

function gwpPayables(User $guardian, User $ward): array
{
    return test()->actingAs($guardian)->getJson(route('guardian.wards.payables', ['ward' => $ward->id]))->assertOk()->assertJsonStructure(['data'])->json('data');
}

function gwpKeys(User $guardian, User $ward): array
{
    return collect(gwpPayables($guardian, $ward))->pluck('key')->sort()->values()->all();
}

// --- who may ask ------------------------------------------------------------------------------------------------------

test('only the ward\'s guardian that counts, while the ward is a minor, may see what there is to pay for', function (Closure $setup) {
    [$viewer, $wardId] = $setup();

    test()->actingAs($viewer)->getJson(route('guardian.wards.payables', ['ward' => $wardId]))->assertNotFound();
})->with([
    'a stranger' => [function () {
        $ward = gwpWard();
        gwpGuardianOf($ward);

        return [User::factory()->adult()->create(), $ward->id];
    }],
    'the ward themselves' => [function () {
        $ward = gwpWard();
        gwpGuardianOf($ward);

        return [$ward, $ward->id];
    }],
    'a guardian whose guardianship has ended' => [function () {
        $ward = gwpWard();
        $guardian = gwpGuardianOf($ward);
        gwpGuardianOf($ward);
        Guardianship::query()->where('guardian_id', $guardian->id)->delete();

        return [$guardian, $ward->id];
    }],
    'a guardian who no longer counts (now under 18 themselves)' => [function () {
        $ward = gwpWard();
        $guardian = gwpGuardianOf($ward);
        $guardian->forceFill(['dob' => now()->subYears(16)->toDateString()])->save();

        return [$guardian, $ward->id];
    }],
    'a guardian of a ward who is now an adult' => [function () {
        $ward = User::factory()->adult()->create();

        return [gwpGuardianOf($ward), $ward->id];
    }],
    'an account that doesn\'t exist' => [fn () => [User::factory()->adult()->create(), 999999999]],
    'a ward whose account was deleted' => [function () {
        $ward = gwpWard();
        $guardian = gwpGuardianOf($ward);
        $ward->delete();

        return [$guardian, $ward->id];
    }],
]);

test('a guardian whose own account is suspended is refused before anything about the ward is looked at', function () {
    $ward = gwpWard();
    $guardian = gwpGuardianOf($ward);
    gwpGuardianOf($ward);
    gwpTherapy($ward);
    gwpSuspend($guardian);

    // The account suspension middleware (EnsureAccountIsNotSuspended) answers, with nothing about the ward.
    $this->actingAs($guardian)->getJson(route('guardian.wards.payables', ['ward' => $ward->id]))->assertForbidden()->assertJsonMissingPath('data');
});

test('a guest is sent to sign in', function () {
    $ward = gwpWard();

    $this->getJson(route('guardian.wards.payables', ['ward' => $ward->id]))->assertUnauthorized();
});

// --- what is listed ---------------------------------------------------------------------------------------------------

test('each kind of payable is listed with only what the card shows', function () {
    $ward = gwpWard();
    $guardian = gwpGuardianOf($ward);
    $therapy = gwpTherapy($ward);
    $perSessionTherapy = gwpTherapy($ward, 'PER_SESSION');
    $inPerson = gwpSession($perSessionTherapy, ['type' => 'IN_PERSON', 'start_time' => now()->addDays(2), 'end_time' => now()->addDays(2)->addHour()]);
    $group = gwpGroup('PER_THERAPY', $ward);
    $perSessionGroup = gwpGroup('PER_SESSION', $ward);
    $groupSession = gwpSession($perSessionGroup);

    $rows = collect(gwpPayables($guardian, $ward))->keyBy('key');

    expect($rows->keys()->sort()->values()->all())->toBe(collect([
        "therapy-{$therapy->id}", "group_therapy-{$group->id}", "session-{$inPerson->id}", "session-{$groupSession->id}",
    ])->sort()->values()->all());

    expect($rows["therapy-{$therapy->id}"])->toBe([
        'key' => "therapy-{$therapy->id}", 'subject' => 'therapy', 'id' => $therapy->id, 'kind' => 'individual', 'per' => 'therapy',
        'label' => 'Therapy with '.$therapy->counsellor->name, 'name' => null, 'amount' => 15000, 'currency' => 'GHS', 'startsAt' => null, 'inPerson' => null,
    ]);
    expect($rows["group_therapy-{$group->id}"])->toBe([
        'key' => "group_therapy-{$group->id}", 'subject' => 'group_therapy', 'id' => $group->id, 'kind' => 'group', 'per' => 'therapy',
        'label' => 'Group therapy (started '.$group->created_at->format('j M Y').')', 'name' => 'gwp secret group name', 'amount' => 10000, 'currency' => 'GHS', 'startsAt' => null, 'inPerson' => null,
    ]);
    // An in-person session at its in-person price, with its date.
    expect($rows["session-{$inPerson->id}"])->toMatchArray([
        'subject' => 'session', 'kind' => 'individual', 'per' => 'session', 'amount' => 9000, 'inPerson' => true,
        'startsAt' => $inPerson->start_time->toIso8601String(),
    ]);
    expect($rows["session-{$groupSession->id}"])->toMatchArray(['subject' => 'session', 'kind' => 'group', 'per' => 'session', 'amount' => 10000, 'inPerson' => false, 'name' => 'gwp secret group name'])
        // A 1:1's session has no name: it keeps its label.
        ->and($rows["session-{$inPerson->id}"]['name'])->toBeNull();
});

test('an anonymous therapy is labelled as on a receipt, without its counsellor', function () {
    $ward = gwpWard();
    $guardian = gwpGuardianOf($ward);
    $therapy = gwpTherapy($ward, attributes: ['anonymous' => true]);
    $perSession = gwpTherapy($ward, 'PER_SESSION', ['anonymous' => true]);
    gwpSession($perSession);

    $rows = gwpPayables($guardian, $ward);

    expect(collect($rows)->pluck('label')->unique()->values()->all())->toBe([__('payments.receipt.pdf.therapy')])
        ->and(json_encode($rows))->not->toContain('Gwpcounsellor');
});

// SCRUM-623: a group's own name is on its card (the user's decision), but never a 1:1's or a session's name.
test('a card carries nothing about members, counsellors (beyond the label), the story or what was said', function () {
    $ward = gwpWard();
    $guardian = gwpGuardianOf($ward);
    $fellow = User::factory()->create(['firstName' => 'Gwpfellowmember', 'dob' => now()->subYears(30)->toDateString()]);
    $group = gwpGroup('PER_THERAPY', $ward, $fellow);
    gwpSession(gwpGroup('PER_SESSION', $ward, $fellow));
    gwpSession(gwpTherapy($ward, 'PER_SESSION'));
    gwpTherapy($ward);

    $rows = gwpPayables($guardian, $ward);
    $json = json_encode($rows);

    expect($rows)->toHaveCount(4);
    foreach ($rows as $row) {
        expect(array_keys($row))->toBe(['key', 'subject', 'id', 'kind', 'per', 'label', 'name', 'amount', 'currency', 'startsAt', 'inPerson']);
    }
    expect(collect($rows)->pluck('name')->filter()->unique()->values()->all())->toBe(['gwp secret group name']);
    $json = str_replace('gwp secret group name', '', $json);
    foreach (['gwp secret', 'Gwpfellowmember', 'Gwpgroupcounsellor', $fellow->email, $ward->email] as $secret) {
        expect($json)->not->toContain($secret);
    }
    expect($group->fresh()->users()->count())->toBe(2);
});

test('what the payment would refuse is left out', function (Closure $setup) {
    $ward = gwpWard();
    $guardian = gwpGuardianOf($ward);
    $listed = gwpTherapy($ward);

    $setup($ward, $guardian);

    expect(gwpKeys($guardian, $ward))->toBe(["therapy-{$listed->id}"]);
})->with([
    'a 1:1 already paid by the ward' => [fn (User $ward) => gwpPaid($ward, gwpTherapy($ward))],
    'a 1:1 already paid by a guardian' => [fn (User $ward, User $guardian) => gwpPaid($ward, gwpTherapy($ward), $guardian)],
    'a group place already paid' => [fn (User $ward) => gwpPaid($ward, gwpGroup('PER_THERAPY', $ward))],
    'a session already paid' => [fn (User $ward) => gwpPaid($ward, gwpSession(gwpTherapy($ward, 'PER_SESSION')))],
    'a free therapy' => [fn (User $ward) => gwpTherapy($ward, attributes: ['payment_type' => 'FREE'])],
    'a free session of a paid per-session therapy' => [fn (User $ward) => gwpSession(gwpTherapy($ward, 'PER_SESSION'), ['payment_type' => 'FREE'])],
    'an ended therapy' => [fn (User $ward) => gwpTherapy($ward, attributes: ['status' => 'ENDED'])],
    'a session that has finished' => [fn (User $ward) => gwpSession(gwpTherapy($ward, 'PER_SESSION'), ['status' => 'HELD', 'start_time' => now()->subDay(), 'end_time' => now()->subDay()->addHour()])],
    'a session whose time has passed' => [fn (User $ward) => gwpSession(gwpTherapy($ward, 'PER_SESSION'), ['start_time' => now()->subDay(), 'end_time' => now()->subDay()->addHour()])],
    'a per-session therapy itself (only its sessions are paid)' => [fn (User $ward) => gwpTherapy($ward, 'PER_SESSION')],
    'someone else\'s therapy' => [fn () => gwpTherapy(User::factory()->adult()->create())],
    'a group the ward isn\'t in' => [fn () => gwpGroup('PER_THERAPY', User::factory()->adult()->create())],
    'a group with no counsellor to share the payment yet' => [function (User $ward) {
        // Started by a member, its only counsellor gone.
        $group = gwpGroup('PER_THERAPY', $ward);
        $group->counsellors()->detach();
        $group->forceFill(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id])->save();
    }],
    'a therapy the guardian is the counsellor on' => [fn (User $ward, User $guardian) => gwpTherapy($ward, attributes: [
        'counsellor_id' => Counsellor::factory()->create(['user_id' => $guardian->id])->id,
    ])],
    'a 1:1 the ward\'s organisation\'s retainer covers' => [fn (User $ward) => gwpRetainerFor($ward, gwpTherapy($ward))],
]);

test('a current session is listed; only the next ones are offered at a time', function () {
    $ward = gwpWard();
    $guardian = gwpGuardianOf($ward);
    $therapy = gwpTherapy($ward, 'PER_SESSION');
    $now = gwpSession($therapy, ['status' => 'IN_SESSION', 'start_time' => now()->subMinutes(10), 'end_time' => now()->addMinutes(50)]);
    foreach (range(1, 12) as $day) {
        gwpSession($therapy, ['start_time' => now()->addDays($day), 'end_time' => now()->addDays($day)->addHour()]);
    }

    $keys = collect(gwpPayables($guardian, $ward))->pluck('key');

    expect($keys)->toHaveCount(10)->and($keys->first())->toBe("session-{$now->id}");
});

test('the cap counts sessions that can be paid for, so refused ones never hide a payable one', function () {
    $ward = gwpWard();
    $guardian = gwpGuardianOf($ward);
    $covered = gwpTherapy($ward, 'PER_SESSION');
    gwpRetainerFor($ward, $covered);
    foreach (range(1, 12) as $hour) {
        gwpSession($covered, ['start_time' => now()->addHours($hour), 'end_time' => now()->addHours($hour)->addMinutes(50)]);
    }
    $groupSession = gwpSession(gwpGroup('PER_SESSION', $ward), ['start_time' => now()->addDays(3), 'end_time' => now()->addDays(3)->addHour()]);

    expect(gwpKeys($guardian, $ward))->toBe(["session-{$groupSession->id}"]);
});

test('a ward whose own account is suspended has nothing to pay for', function () {
    $ward = gwpWard();
    $guardian = gwpGuardianOf($ward);
    gwpTherapy($ward);
    gwpSession(gwpGroup('PER_SESSION', $ward));
    gwpSuspend($ward);

    expect(gwpPayables($guardian, $ward))->toBe([]);
});

test('paying for a members-only group\'s session gives the guardian nothing of the session itself', function () {
    $ward = gwpWard();
    $guardian = gwpGuardianOf($ward);
    $session = gwpSession(gwpGroup('PER_SESSION', $ward), ['status' => 'IN_SESSION', 'start_time' => now()->subMinutes(5), 'end_time' => now()->addMinutes(55)]);

    expect(gwpKeys($guardian, $ward))->toBe(["session-{$session->id}"]);

    Message::factory()->create(['for_id' => $session->id, 'for_type' => Session::class, 'content' => 'gwp secret said in session', 'from_type' => User::class, 'from_id' => $ward->id]);

    expect($this->actingAs($guardian)->getJson(route('api.sessions.show', ['sessionId' => $session->id]))->status())->toBeIn([403, 404]);
    // Joining the video is refused with its own wording (422 "You are not allowed to join this session."), and no room or token.
    $join = $this->actingAs($guardian)->postJson(route('sessions.video.join', ['sessionId' => $session->id]));
    expect($join->status())->toBeIn([403, 404, 422])
        ->and(array_keys($join->json()))->toBe(['message', 'videoConsentRequired']);
    // The messages endpoint answers anyone it refuses with an empty list (MessageService::getSessionMessages).
    $messages = $this->actingAs($guardian)->getJson(route('api.session.messages.get', ['sessionId' => $session->id]));
    expect($messages->json())->toBe([])->and($messages->getContent())->not->toContain('gwp secret');
});

test('nothing to pay for is an empty list', function () {
    $ward = gwpWard();

    expect(gwpPayables(gwpGuardianOf($ward), $ward))->toBe([]);
});

// --- paying from the card ---------------------------------------------------------------------------------------------

test('a guardian pays from a card and is brought back to the hub, and the card is gone', function () {
    $ward = gwpWard();
    $guardian = gwpGuardianOf($ward);
    $therapy = gwpTherapy($ward);
    [$row] = gwpPayables($guardian, $ward);

    $authorizationUrl = $this->actingAs($guardian)
        ->postJson(route('transactions.initiate.'.$row['subject'], ['therapyId' => $row['id']]), ['wardId' => $ward->id])
        ->assertOk()
        ->json('authorizationUrl');

    $this->actingAs($guardian)->get($authorizationUrl)->assertRedirect(route('guardian.wards'))->assertSessionHas('transactionStatus', TransactionStatusEnum::success->value);

    expect(Transaction::query()->where('for_type', Therapy::class)->where('for_id', $therapy->id)->sole()->only(['user_id', 'payer_id', 'status']))
        ->toBe(['user_id' => $ward->id, 'payer_id' => $guardian->id, 'status' => TransactionStatusEnum::success->value])
        ->and(gwpPayables($guardian, $ward))->toBe([]);

    // The hub shows how it went (the flash reaches the page).
    $this->actingAs($guardian)->withSession(['transactionStatus' => TransactionStatusEnum::success->value])->get(route('guardian.wards'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('transactionStatus', TransactionStatusEnum::success->value));
});

test('a card stays while the ward\'s own checkout is open, and paying says someone else has started', function () {
    $ward = gwpWard();
    $guardian = gwpGuardianOf($ward);
    $therapy = gwpTherapy($ward);
    $this->actingAs($ward)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))->assertOk();

    expect(gwpKeys($guardian, $ward))->toBe(["therapy-{$therapy->id}"]);

    $this->actingAs($guardian)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]), ['wardId' => $ward->id])
        ->assertStatus(409)
        ->assertJsonPath('message', __('payments.errors.payment_in_progress'));
});

// --- the hub --------------------------------------------------------------------------------------------------------

test('the hub lists a pay section for each minor ward the guardian counts for, by first name only', function () {
    $guardian = User::factory()->adult()->create();
    $minor = gwpWard(['firstName' => 'Gwpminor']);
    $adult = User::factory()->adult()->create();
    foreach ([$minor, $adult] as $ward) {
        Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);
    }

    $this->actingAs($guardian)->get(route('guardian.wards'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('payingWards', [['id' => $minor->id, 'firstName' => 'Gwpminor']])
            ->where('transactionStatus', null));
});

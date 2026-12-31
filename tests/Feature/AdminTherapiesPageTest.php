<?php

use App\Enums\AdministratorTypeEnum;
use App\Enums\ReportStatusEnum;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Report;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\Therapy;
use App\Models\User;
use App\Models\VideoSession;
use Illuminate\Support\Facades\Log;

// SCRUM-491 (the user's decision 2026-12-04): the administrator's therapies page, from which a therapy is deleted
// through its own delete route.

function atpAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::normal->value]))->create();
}

function atpTherapy(array $overrides = [], ?User $client = null, ?User $counsellorUser = null): Therapy
{
    $client ??= User::factory()->adult()->create();
    $counsellorUser ??= User::factory()->adult()->create();

    return Therapy::factory()->create(array_merge([
        'addedby_type' => User::class, 'addedby_id' => $client->id,
        'counsellor_id' => Counsellor::factory()->create(['user_id' => $counsellorUser->id])->id,
        'anonymous' => false, 'public' => true,
    ], $overrides));
}

function atpRows($test, User $as, array $query = []): array
{
    $rows = null;
    $test->actingAs($as)->get(route('administrator.therapies', $query))->assertOk()
        ->assertInertia(function ($page) use (&$rows) {
            $page->component('Admin/Therapies');
            $rows = $page->toArray()['props']['therapies'];
        });

    return $rows;
}

function atpRecordingUnderComplaint(Therapy $therapy): SessionRecording
{
    $session = Session::factory()->create(['for_id' => $therapy->id, 'for_type' => Therapy::class, 'type' => 'ONLINE', 'status' => 'HELD']);
    $call = VideoSession::create(['session_id' => $session->id, 'provider' => 'fake', 'provider_room_id' => "fake-{$session->id}", 'started_at' => now(), 'ended_at' => now()]);
    $report = new Report(['description' => 'A complaint.', 'data' => []]);
    $report->addedby()->associate(User::factory()->adult()->create());
    $report->reportable()->associate($session);
    $report->save();
    $report->forceFill(['status' => ReportStatusEnum::open->value])->save();

    return SessionRecording::create([
        'video_session_id' => $call->id, 'session_id' => $session->id, 'requested_by_user_id' => $therapy->counsellor->user_id,
        'status' => SessionRecordingStatusEnum::available, 'provider' => 'fake',
    ]);
}

beforeEach(function () {
    config(['video.provider' => 'fake']);
});

test('only administrators reach the therapies page', function () {
    $this->get(route('administrator.therapies'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->adult()->create())->get(route('administrator.therapies'))->assertRedirect(route('home'));

    expect(atpRows($this, atpAdmin())['data'])->toBe([]);
});

test('it lists individual therapies with only the client\'s and counsellor\'s usernames, newest first, 20 a page', function () {
    $client = User::factory()->adult()->create(['username' => 'atp_client']);
    $counsellorUser = User::factory()->adult()->create(['username' => 'atp_counsellor']);
    $first = atpTherapy(['name' => 'Oldest'], $client, $counsellorUser);
    Therapy::factory()->count(20)->create(['anonymous' => false, 'public' => true]);

    $rows = atpRows($this, atpAdmin());

    expect($rows['meta']['total'])->toBe(21)
        ->and($rows['data'])->toHaveCount(20)
        ->and(atpRows($this, atpAdmin(), ['page' => 2])['data'][0])->toMatchArray([
            'id' => $first->id, 'type' => 'individual', 'name' => 'Oldest', 'nameHidden' => false, 'client' => 'atp_client', 'counsellor' => 'atp_counsellor',
            'clientHidden' => false, 'owner' => null, 'ownerHidden' => false, 'viewerTakesPart' => false,
        ])
        ->and(array_keys($rows['data'][0]))->toBe(['id', 'type', 'name', 'nameHidden', 'status', 'statusLabel', 'createdAt', 'clientHidden', 'client', 'counsellor', 'ownerHidden', 'owner', 'viewerTakesPart', 'url']);
});

test('an anonymous therapy\'s client is neither shown nor found, and help chats aren\'t listed', function () {
    $client = User::factory()->adult()->create(['username' => 'atp_hidden_client']);
    atpTherapy(['name' => 'Quiet one', 'anonymous' => true], $client);
    atpTherapy(['name' => 'Help', 'is_help_chat' => true]);

    $rows = atpRows($this, atpAdmin())['data'];

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['client'])->toBeNull()
        ->and($rows[0]['clientHidden'])->toBeTrue()
        ->and(atpRows($this, atpAdmin(), ['search' => 'atp_hidden'])['data'])->toBe([]);
});

test('the search matches the therapy\'s name, the client and the counsellor', function (string $term) {
    atpTherapy(['name' => 'Morning talks'], User::factory()->adult()->create(['username' => 'atp_searchclient']), User::factory()->adult()->create(['username' => 'atp_searchcounsellor']));
    atpTherapy(['name' => 'Something else']);

    expect(array_column(atpRows($this, atpAdmin(), ['search' => $term])['data'], 'name'))->toBe(['Morning talks']);
})->with(['Morning', 'atp_searchclient', 'atp_searchcounsellor']);

test('groups are listed with whoever created them', function () {
    $owner = User::factory()->adult()->create(['username' => 'atp_owner']);
    GroupTherapy::factory()->create(['name' => 'Circle', 'addedby_type' => User::class, 'addedby_id' => $owner->id, 'public' => true, 'anonymous' => false]);
    atpTherapy(['name' => 'Not a group']);

    $rows = atpRows($this, atpAdmin(), ['type' => 'group'])['data'];

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['type' => 'group', 'name' => 'Circle', 'owner' => 'atp_owner', 'client' => null, 'counsellor' => null])
        ->and(array_column(atpRows($this, atpAdmin(), ['type' => 'group', 'search' => 'atp_owner'])['data'], 'name'))->toBe(['Circle']);
});

test('the page shows an administrator the therapies they take part in as such', function () {
    $admin = atpAdmin();
    atpTherapy([], $admin);

    expect(atpRows($this, $admin)['data'][0]['viewerTakesPart'])->toBeTrue();
});

test('deleting from the page (JSON) honours the administrator\'s "recordings now" despite a complaint', function () {
    $therapy = atpTherapy();
    $recording = atpRecordingUnderComplaint($therapy);

    $this->actingAs(atpAdmin())->deleteJson(route('therapies.delete', ['therapyId' => $therapy->id]), ['deleteRecordingsNow' => true])
        ->assertOk()->assertExactJson(['status' => true]);

    expect($therapy->fresh()->trashed())->toBeTrue()
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::admin_deleted);
});

test('deleting from the page without the box keeps recordings under complaint and says so', function () {
    $therapy = atpTherapy();
    $recording = atpRecordingUnderComplaint($therapy);

    $this->actingAs(atpAdmin())->deleteJson(route('therapies.delete', ['therapyId' => $therapy->id]))
        ->assertOk()->assertJson(['recordingsKeptMessage' => __('therapy.recordings.kept_after_delete', ['days' => 7])]);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available);
});

test('an administrator can delete a group from the page', function () {
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id]);

    $this->actingAs(atpAdmin())->deleteJson(route('group.therapies.delete', ['groupTherapyId' => $group->id]))->assertOk();

    expect($group->fresh()->trashed())->toBeTrue();
});

test('the sidebar lists the therapies page under People', function () {
    $this->actingAs(atpAdmin())->get(route('administrator.therapies'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('adminNavigation.1.items.2.route', 'administrator.therapies'));
});

// --- Security review of the admin page ---------------------------------------------------------------------------------

test('a private therapy\'s name isn\'t listed and name search finds only public ones', function () {
    atpTherapy(['name' => 'Secret circle', 'public' => false]);
    atpTherapy(['name' => 'Secret but public']);

    $rows = atpRows($this, atpAdmin())['data'];
    $private = collect($rows)->firstWhere('nameHidden', true);

    expect($private['name'])->toBeNull()
        ->and(array_column(atpRows($this, atpAdmin(), ['search' => 'Secret'])['data'], 'name'))->toBe(['Secret but public']);
});

test('a group creator the group page hides is hidden here and never found by search', function (array $group, bool $anonymousMembership) {
    $owner = User::factory()->adult()->create(['username' => 'atp_masked_owner']);
    $therapy = GroupTherapy::factory()->create(array_merge(['name' => 'Masked', 'addedby_type' => User::class, 'addedby_id' => $owner->id, 'public' => true], $group));
    if ($anonymousMembership) {
        $therapy->users()->attach($owner->id, ['anonymous' => true, 'was_minor_at_join' => false]);
    }

    $row = atpRows($this, atpAdmin(), ['type' => 'group'])['data'][0];

    expect($row['owner'])->toBeNull()
        ->and($row['ownerHidden'])->toBeTrue()
        ->and(atpRows($this, atpAdmin(), ['type' => 'group', 'search' => 'atp_masked_owner'])['data'])->toBe([]);
})->with([
    'an anonymous group' => [['anonymous' => true], false],
    'the creator\'s own anonymous membership' => [['anonymous' => false], true],
]);

test('statuses are shown as words', function () {
    atpTherapy(['status' => 'IN_SESSION']);

    expect(atpRows($this, atpAdmin())['data'][0]['statusLabel'])->toBe('In session');
});

// SCRUM-587: a guardian-administrator gets what any guardian gets -- deleting their ward's therapy is refused.
test('a guardian of the client counts as involved: listed as such, "recordings now" not offered, and the delete refused', function () {
    Log::spy();
    $admin = atpAdmin();
    $therapy = atpTherapy();
    Guardianship::query()->create(['guardian_id' => $admin->id, 'ward_id' => $therapy->addedby_id]);
    $recording = atpRecordingUnderComplaint($therapy);

    expect(atpRows($this, $admin)['data'][0]['viewerTakesPart'])->toBeTrue();
    $this->actingAs($admin)->get(route('therapies.get', ['therapyId' => $therapy->id]))
        ->assertInertia(fn ($page) => $page->where('canDeleteRecordingsNow', false));

    $this->actingAs($admin)->deleteJson(route('therapies.delete', ['therapyId' => $therapy->id]), ['deleteRecordingsNow' => true])->assertStatus(422);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and(Therapy::query()->find($therapy->id))->not->toBeNull();
    Log::shouldNotHaveReceived('notice', [Mockery::on(fn ($message) => $message === 'An administrator deleted a therapy.'), Mockery::any()]);
});

test('the therapy page offers "recordings now" only to an administrator it doesn\'t involve', function () {
    $therapy = atpTherapy();

    $this->actingAs(atpAdmin())->get(route('therapies.get', ['therapyId' => $therapy->id]))
        ->assertInertia(fn ($page) => $page->where('canDeleteRecordingsNow', true));
    $this->actingAs($therapy->addedby)->get(route('therapies.get', ['therapyId' => $therapy->id]))
        ->assertInertia(fn ($page) => $page->where('canDeleteRecordingsNow', false));
});

test('every deletion by an administrator outside the therapy is logged, either kind', function () {
    Log::spy();
    $admin = atpAdmin();
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id]);
    $therapy = atpTherapy();

    $this->actingAs($admin)->deleteJson(route('group.therapies.delete', ['groupTherapyId' => $group->id]))->assertOk();
    $this->actingAs($admin)->deleteJson(route('therapies.delete', ['therapyId' => $therapy->id]), ['deleteRecordingsNow' => true])->assertOk();

    Log::shouldHaveReceived('notice')->withArgs(fn ($message, $context) => $message === 'An administrator deleted a therapy.'
        && $context['therapy_type'] === 'group' && $context['therapy_id'] === $group->id && $context['recordings_deleted_now'] === false)->once();
    Log::shouldHaveReceived('notice')->withArgs(fn ($message, $context) => $message === 'An administrator deleted a therapy.'
        && $context['therapy_type'] === 'individual' && $context['therapy_id'] === $therapy->id && $context['recordings_deleted_now'] === true
        && $context['admin_user_id'] === $admin->id)->once();
});

test('the person deleting is told neutrally, and only when a hold really keeps a recording', function () {
    config(['video.recording.complaint_hold_max_days' => 1]);
    $therapy = atpTherapy();
    $recording = atpRecordingUnderComplaint($therapy);
    // Past its expiry by more than the cap: the complaint can't keep it.
    $recording->update(['expires_at' => now()->subDays(3)]);

    $this->actingAs($therapy->addedby)->deleteJson(route('therapies.delete', ['therapyId' => $therapy->id]))
        ->assertOk()->assertExactJson(['status' => true]);

    expect(__('therapy.recordings.kept_after_delete'))->not->toContain('complaint');
});

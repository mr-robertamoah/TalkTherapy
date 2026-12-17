<?php

use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorRecognitionEventEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\AdminContentAccess;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorRecognition;
use App\Models\CounsellorRecognitionEvent;
use App\Models\Organization;
use App\Models\Request as RequestModel;
use App\Models\Testimonial;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminListFilters;
use Database\Seeders\AdminListPagingDemoSeeder;
use Illuminate\Support\Facades\Notification;

// SCRUM-555: admin lists 2/2 -- testimonials, the read log, recognition history, therapies, requests to resolve and
// organisation billing. Helpers are file-local and alpc-prefixed (--parallel).

beforeEach(fn () => Notification::fake());

function alpcAdmin(bool $super = true): User
{
    return User::factory()->adult()->has(Administrator::factory()->state([
        'type' => $super ? AdministratorTypeEnum::super->value : AdministratorTypeEnum::normal->value,
    ]))->create(['email_verified_at' => now()]);
}

function alpcList($response, string $prop): array
{
    return json_decode(json_encode($response->assertOk()->viewData('page')['props'][$prop]), true);
}

function alpcIds(array $list): array
{
    return collect($list['data'])->pluck('id')->all();
}

function alpcTestimonial(User|Counsellor $by, array $attributes = []): Testimonial
{
    $testimonial = new Testimonial(['content' => $attributes['content'] ?? 'Seeded testimonial.', 'use' => $attributes['use'] ?? false]);
    $testimonial->addedby()->associate($by);
    $testimonial->save();
    if (isset($attributes['created_at'])) {
        $testimonial->forceFill(['created_at' => $attributes['created_at']])->saveQuietly();
    }

    return $testimonial;
}

test('testimonials are paged, searched and filtered on the admin page; the public list is unchanged', function () {
    $admin = alpcAdmin();
    $writer = User::factory()->adult()->create(['firstName' => 'Writerly']);
    foreach (range(1, AdminListFilters::PER_PAGE) as $i) {
        alpcTestimonial($writer, ['created_at' => now()->subDays($i)]);
    }
    $shown = alpcTestimonial(User::factory()->adult()->create(), ['content' => 'Life-changing support.', 'use' => true, 'created_at' => '2026-05-05 09:00:00']);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id, 'name' => 'Dr. Testimonius']);
    $byCounsellor = alpcTestimonial($counsellor, ['created_at' => now()->subYears(2)]);
    $list = fn (array $query = []) => alpcList($this->actingAs($admin)->get(route('administrator.testimonials', $query)), 'testimonials');

    expect($list()['data'])->toHaveCount(20)
        ->and($list()['meta']['total'])->toBe(22)
        ->and($list(['page' => 2])['data'])->toHaveCount(2)
        ->and(alpcIds($list(['status' => 'shown'])))->toBe([$shown->id])
        ->and($list(['status' => 'hidden'])['meta']['total'])->toBe(21)
        ->and(alpcIds($list(['search' => 'Life-changing'])))->toBe([$shown->id])
        ->and($list(['search' => 'Writerly'])['meta']['total'])->toBe(20)
        ->and(alpcIds($list(['search' => 'Testimonius'])))->toBe([$byCounsellor->id])
        ->and(alpcIds($list(['from' => '2026-05-05', 'to' => '2026-05-05'])))->toBe([$shown->id])
        ->and($list(['status' => 'everything'])['filters'])->toBe([]);

    // The public list (the About page) still lists them as before.
    $this->getJson(route('api.testimonials'))->assertOk()->assertJsonPath('meta.total', 22);
});

test('the read log is 20 a page in the standard shape, by what was read and the day; a bad kind is ignored', function () {
    $admin = alpcAdmin();
    foreach (range(1, AdminListFilters::PER_PAGE) as $i) {
        AdminContentAccess::query()->create(['admin_user_id' => $admin->id, 'resource' => AdminContentAccess::THERAPY, 'subject_type' => Therapy::class, 'subject_id' => 1]);
    }
    // Append-only: written on the day it happened.
    $this->travelTo('2026-06-06 08:00:00');
    $licence = AdminContentAccess::query()->create(['admin_user_id' => $admin->id, 'resource' => AdminContentAccess::LICENSE_DOCUMENT, 'subject_type' => Therapy::class, 'subject_id' => 1]);
    $this->travelBack();
    $list = fn (array $query = []) => alpcList($this->actingAs($admin)->get(route('administrator.content-accesses', $query)), 'accesses');

    $first = $list();
    expect(array_keys($first))->toBe(['data', 'links', 'meta', 'pageName', 'filters', 'defaults', 'options'])
        ->and($first['data'])->toHaveCount(20)
        ->and($first['data'][0]['resourceLabel'])->toBeString()
        ->and(alpcIds($list(['resource' => AdminContentAccess::LICENSE_DOCUMENT])))->toBe([$licence->id])
        ->and(alpcIds($list(['from' => '2026-06-06', 'to' => '2026-06-06'])))->toBe([$licence->id])
        ->and($list(['resource' => 'not_a_kind'])['meta']['total'])->toBe(21);
});

test('the month\'s recognition history is paged on events_page', function () {
    $admin = alpcAdmin();
    $recognition = CounsellorRecognition::query()->forceCreate([
        'counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id])->id,
        'month' => CounsellorRecognition::decidableMonths()[0]->format('Y-m-d'), 'decision' => 'approved',
    ]);
    foreach (range(1, AdminListFilters::PER_PAGE + 1) as $i) {
        CounsellorRecognitionEvent::query()->forceCreate(['recognition_id' => $recognition->id, 'user_id' => $admin->id, 'event' => CounsellorRecognitionEventEnum::approved->value]);
    }
    $events = fn (array $query = []) => alpcList($this->actingAs($admin)->get(route('administrator.recognition', $query)), 'events');

    expect($events()['data'])->toHaveCount(20)
        ->and($events()['pageName'])->toBe('events_page')
        ->and($events(['events_page' => 2])['data'])->toHaveCount(1);
});

test('therapies are 20 a page and filter by status; the kind stays the page\'s own', function () {
    $admin = alpcAdmin();
    Therapy::factory()->count(AdminListFilters::PER_PAGE)->create(['status' => TherapyStatusEnum::in_session->value]);
    $ended = Therapy::factory()->create(['status' => TherapyStatusEnum::ended->value]);
    $list = fn (array $query = []) => alpcList($this->actingAs($admin)->get(route('administrator.therapies', $query)), 'therapies');

    expect($list()['data'])->toHaveCount(20)
        ->and($list()['meta']['total'])->toBe(21)
        ->and(alpcIds($list(['status' => TherapyStatusEnum::ended->value])))->toBe([$ended->id])
        ->and(collect($list()['options']['status'])->pluck('value')->all())->toBe(TherapyStatusEnum::values())
        ->and($list(['type' => 'group', 'status' => TherapyStatusEnum::ended->value])['data'])->toBe([]);
});

test('requests to resolve filter by the day sent, and only by the types the viewer may see', function () {
    $admin = alpcAdmin(super: false);
    $old = new RequestModel(['type' => RequestTypeEnum::ageVerification->value, 'status' => 'PENDING', 'data' => ['attestation' => 'True.', 'attestedDob' => '1990-01-01']]);
    $sender = User::factory()->adult()->create();
    $old->from()->associate($sender);
    $old->for()->associate($sender);
    $old->save();
    $old->forceFill(['created_at' => '2026-07-07 07:00:00'])->saveQuietly();
    $list = fn (array $query = []) => alpcList($this->actingAs($admin)->get(route('administrator.requests', $query)), 'requests');

    expect(alpcIds($list(['from' => '2026-07-07', 'to' => '2026-07-07'])))->toBe([$old->id])
        ->and($list(['from' => '2026-07-08'])['data'])->toBe([])
        ->and(collect($list()['options']['type'])->pluck('value')->all())->not->toContain(RequestTypeEnum::safeguardingException->value);
});

test('organisation billing is 20 a page', function () {
    $admin = alpcAdmin();
    Organization::factory()->count(AdminListFilters::PER_PAGE + 1)->create(['billing_suspended_at' => now()->subDay(), 'billing_suspension_reason' => 'Seeded.']);
    $list = fn (array $query = []) => alpcList($this->actingAs($admin)->get(route('administrator.organization_billing', $query)), 'organizations');

    expect($list()['data'])->toHaveCount(20)
        ->and($list(['page' => 2])['data'])->toHaveCount(1)
        ->and(array_keys($list()))->toContain('filters', 'options', 'pageName');
});

test('the demo seeder gives every SCRUM-555 list a second page, once', function () {
    config(['safety.enabled' => true]);
    $admin = alpcAdmin();
    $this->seed(AdminListPagingDemoSeeder::class);
    $this->seed(AdminListPagingDemoSeeder::class);
    $list = fn (string $route, string $prop, array $query = []) => alpcList($this->actingAs($admin)->get(route($route, $query)), $prop);

    foreach ([
        $list('administrator.users', 'users'),
        $list('administrator.counsellors', 'counsellors'),
        $list('administrator.counsellor_verification', 'requests'),
        $list('administrator.counsellor_verification', 'renewals', ['view' => 'renewals']),
        $list('administrator.therapies', 'therapies'),
        $list('administrator.reports', 'reports', ['status' => 'resolved']),
        $list('administrator.suspensions', 'suspensions'),
        $list('administrator.safety_flags', 'closedFlags', ['status' => 'RESOLVED']),
        $list('administrator.help_requests', 'archive'),
        $list('administrator.safeguarding_exceptions', 'exceptions'),
        $list('administrator.testimonials', 'testimonials'),
        $list('administrator.how_tos', 'howTos'),
        $list('administrator.content-accesses', 'accesses'),
        $list('administrator.recognition', 'events'),
        $list('administrator.organizations', 'organizations'),
        $list('administrator.organization_billing', 'organizations'),
        $list('administrator.requests', 'requests'),
    ] as $page) {
        expect($page['meta']['last_page'])->toBeGreaterThan(1)->and($page['data'])->toHaveCount(20);
    }
    expect(User::query()->where('username', AdminListPagingDemoSeeder::MINOR)->count())->toBe(1)
        ->and(Therapy::query()->where('name', 'like', 'List Paging Therapy %')->count())->toBe(22);
});

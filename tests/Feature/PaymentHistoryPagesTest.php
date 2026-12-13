<?php

use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Organization;
use App\Models\Refund;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\PaymentHistoryDemoSeeder;
use Inertia\Testing\AssertableInertia;

// SCRUM-530: "Your payments" (/payments) and SCRUM-534: a guardian's read-only view of a minor ward's payments
// (/guardian/wards/{ward}/payments). Who may see which rows is GetUserTransactionHistoryAction's (PaymentHistoryTest);
// these cover the pages: sign-in, own rows only, filters validated, and every guardian refusal being the same 404.

const PHPAGES_THERAPY_NAME = 'Story about my eating disorder';

function phpages_therapy(User $client): Therapy
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory(), 'name' => 'Ama Counsellor']);

    return Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $client->id,
        'counsellor_id' => $counsellor->id,
        'name' => PHPAGES_THERAPY_NAME,
        'background_story' => 'My secret background story',
        'anonymous' => true,
    ]);
}

function phpages_pay(User $payer, Therapy $therapy, array $overrides = []): Transaction
{
    return Transaction::factory()->create(array_merge([
        'for_type' => Therapy::class,
        'for_id' => $therapy->id,
        'user_id' => $payer->id,
        'amount' => 5000,
        'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value,
    ], $overrides));
}

function phpages_minor(): User
{
    return User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
}

function phpages_guardianOf(User $ward): User
{
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);

    return $guardian;
}

function phpages_ids(AssertableInertia $page): array
{
    return collect($page->toArray()['props']['payments']['data'])->pluck('id')->all();
}

// --- signing in ------------------------------------------------------------------------------------------------------

test('a guest is sent to sign in', function (Closure $url) {
    $this->get($url())->assertRedirect(route('login'));
})->with([
    'own payments' => [fn () => route('payments')],
    'a ward\'s payments' => [fn () => route('guardian.wards.payments', ['ward' => phpages_minor()->id])],
]);

// --- the client's own page ---------------------------------------------------------------------------------------------

test('a client sees only their own payments, newest first, with what each was for', function () {
    $client = User::factory()->adult()->create();
    $therapy = phpages_therapy($client);
    $older = phpages_pay($client, $therapy, ['created_at' => now()->subMonths(2)]);
    $newer = phpages_pay($client, $therapy, ['created_at' => now()->subDay(), 'status' => TransactionStatusEnum::failed->value]);
    $other = User::factory()->adult()->create();
    phpages_pay($other, phpages_therapy($other));

    $response = $this->actingAs($client)->get(route('payments'))->assertOk();

    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Payments/Index')
        ->has('payments.data', 2)
        ->where('payments.data.0.id', $newer->id)
        ->where('payments.data.0.status', TransactionStatusEnum::failed->value)
        ->where('payments.data.0.subjectLabel', 'Therapy with Ama Counsellor')
        ->where('payments.data.0.reference', $newer->reference)
        ->where('payments.data.1.id', $older->id)
        ->where('payments.data.1.amount', 5000)
        ->where('statuses', TransactionStatusEnum::values()));

    $props = json_encode($response->viewData('page')['props']);
    expect($props)->not->toContain(PHPAGES_THERAPY_NAME)->not->toContain('My secret background story');
});

test('a payment the client\'s organisation made shows as such, with no amount', function () {
    $client = User::factory()->adult()->create();
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $sponsored = phpages_pay($client, phpages_therapy($client), ['organization_id' => $organization->id, 'amount' => 77123]);
    Refund::factory()->create(['transaction_id' => $sponsored->id, 'requested_by_id' => $client->id, 'amount' => 77123, 'status' => RefundStatusEnum::success->value]);

    $response = $this->actingAs($client)->get(route('payments'))->assertOk();

    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->where('payments.data.0.paidByOrganization', true)
        ->where('payments.data.0.amount', null)
        ->where('payments.data.0.refunds.0.amount', null)
        ->where('payments.data.0.refunds.0.status', RefundStatusEnum::success->value));
    expect(json_encode($response->viewData('page')['props']))->not->toContain('77123');
});

test('a client with no payments gets an empty list', function () {
    $this->actingAs(User::factory()->adult()->create())->get(route('payments'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Payments/Index')->has('payments.data', 0));
});

test('the list is paged, and paging keeps the filters', function () {
    $client = User::factory()->adult()->create();
    $therapy = phpages_therapy($client);
    foreach (range(1, 12) as $day) {
        phpages_pay($client, $therapy, ['created_at' => now()->subDays($day)]);
    }

    $this->actingAs($client)->get(route('payments', ['status' => 'SUCCESS']))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('payments.data', 10)
            ->where('payments.meta.last_page', 2)
            ->where('payments.meta.total', 12)
            ->where('payments.links.next', fn ($url) => str_contains($url, 'status=SUCCESS') && str_contains($url, 'page=2')));

    $this->get(route('payments', ['status' => 'SUCCESS', 'page' => 2]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('payments.data', 2)->where('payments.meta.current_page', 2));
});

test('the status and date filters narrow the list', function () {
    $client = User::factory()->adult()->create();
    $therapy = phpages_therapy($client);
    $failed = phpages_pay($client, $therapy, ['status' => TransactionStatusEnum::failed->value, 'created_at' => '2026-03-10 09:00:00']);
    $march = phpages_pay($client, $therapy, ['created_at' => '2026-03-20 09:00:00']);
    phpages_pay($client, $therapy, ['created_at' => '2026-05-01 09:00:00']);

    $this->actingAs($client)->get(route('payments', ['status' => 'FAILED']))
        ->assertInertia(function (AssertableInertia $page) use ($failed) {
            expect(phpages_ids($page))->toBe([$failed->id]);
            $page->where('filters.status', 'FAILED');
        });

    $this->get(route('payments', ['from' => '2026-03-01', 'to' => '2026-03-31']))
        ->assertInertia(function (AssertableInertia $page) use ($failed, $march) {
            expect(phpages_ids($page))->toBe([$march->id, $failed->id]);
            $page->where('filters.from', '2026-03-01')->where('filters.to', '2026-03-31');
        });
});

test('bad filters are refused and send the visit back to the page without them', function (array $query, string $field) {
    $client = User::factory()->adult()->create();

    $this->actingAs($client)->get(route('payments', $query))
        ->assertRedirect(route('payments'))
        ->assertSessionHasErrors($field);
})->with([
    'an unknown status' => [['status' => 'STOLEN'], 'status'],
    'a date that isn\'t a day' => [['from' => 'tomorrow'], 'from'],
    'a day that doesn\'t exist' => [['to' => '2026-02-30'], 'to'],
    'a date out of range' => [['from' => '1999-12-31'], 'from'],
    '"to" before "from"' => [['from' => '2026-05-01', 'to' => '2026-04-01'], 'to'],
    'a page that isn\'t a number' => [['page' => 'abc'], 'page'],
]);

test('another user\'s id in the query never shows their payments', function () {
    $client = User::factory()->adult()->create();
    $other = User::factory()->adult()->create();
    phpages_pay($other, phpages_therapy($other));

    $this->actingAs($client)->get(route('payments', ['user' => $other->id, 'subject' => $other->id, 'user_id' => $other->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('payments.data', 0));
});

// --- the guardian's view -------------------------------------------------------------------------------------------------

test('an active guardian of a minor sees the ward\'s payments, read-only and without therapy content', function () {
    $ward = phpages_minor();
    $guardian = phpages_guardianOf($ward);
    $therapy = phpages_therapy($ward);
    $paid = phpages_pay($ward, $therapy, ['amount' => 8000, 'created_at' => now()->subDays(3)]);
    $failed = phpages_pay($ward, $therapy, ['status' => TransactionStatusEnum::failed->value, 'created_at' => now()->subDay()]);
    Refund::factory()->create(['transaction_id' => $paid->id, 'requested_by_id' => $ward->id, 'amount' => 8000, 'status' => RefundStatusEnum::success->value, 'reason' => 'My private reason']);
    phpages_pay($guardian, phpages_therapy($guardian)); // the guardian's own payments aren't the ward's

    $response = $this->actingAs($guardian)->get(route('guardian.wards.payments', ['ward' => $ward->id]))->assertOk();

    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Payments/Ward')
        ->where('ward.id', $ward->id)
        ->where('ward.username', $ward->username)
        ->has('payments.data', 2)
        ->where('payments.data.0.id', $failed->id)
        ->where('payments.data.1.id', $paid->id)
        ->where('payments.data.1.amount', 8000)
        ->where('payments.data.1.subjectLabel', 'Therapy with Ama Counsellor')
        ->where('payments.data.1.refunds.0.amount', 8000)
        ->where('payments.data.1.refunds.0.status', RefundStatusEnum::success->value));

    expect(json_encode($response->viewData('page')['props']))
        ->not->toContain(PHPAGES_THERAPY_NAME)
        ->not->toContain('My secret background story')
        ->not->toContain('My private reason');
});

test('the guardian\'s view is read-only: nothing but GET answers', function () {
    $ward = phpages_minor();
    $guardian = phpages_guardianOf($ward);

    $this->actingAs($guardian)->post(route('guardian.wards.payments', ['ward' => $ward->id]))->assertStatus(405);
    $this->actingAs($ward)->post(route('payments'))->assertStatus(405);
});

test('a guardian is refused with the same 404 whenever the ward\'s payments aren\'t theirs to see', function (Closure $setUp) {
    [$guardian, $wardId] = $setUp();

    $this->actingAs($guardian)->get(route('guardian.wards.payments', ['ward' => $wardId]))->assertNotFound();
})->with([
    'the ward has turned 18' => [function () {
        $ward = phpages_minor();
        $guardian = phpages_guardianOf($ward);
        phpages_pay($ward, phpages_therapy($ward));
        $ward->update(['dob' => now()->subYears(18)->subDay()->toDateString()]);

        return [$guardian, $ward->id];
    }],
    'the guardianship has ended' => [function () {
        $ward = phpages_minor();
        $guardian = phpages_guardianOf($ward);
        phpages_pay($ward, phpages_therapy($ward));
        Guardianship::query()->where('ward_id', $ward->id)->delete();

        return [$guardian, $ward->id];
    }],
    'a different guardian\'s ward' => [function () {
        $myWard = phpages_minor();
        $guardian = phpages_guardianOf($myWard);
        $otherWard = phpages_minor();
        phpages_guardianOf($otherWard);
        phpages_pay($otherWard, phpages_therapy($otherWard));

        return [$guardian, $otherWard->id];
    }],
    'someone who is nobody\'s ward' => [fn () => [User::factory()->adult()->create(), phpages_minor()->id]],
    'their own id' => [function () {
        $guardian = User::factory()->adult()->create();

        return [$guardian, $guardian->id];
    }],
    'an account that doesn\'t exist' => [fn () => [User::factory()->adult()->create(), 999999]],
    'a deleted ward' => [function () {
        $ward = phpages_minor();
        $guardian = phpages_guardianOf($ward);
        $ward->delete();

        return [$guardian, $ward->id];
    }],
]);

test('a ward can\'t read their guardian\'s payments', function () {
    $ward = phpages_minor();
    $guardian = phpages_guardianOf($ward);
    phpages_pay($guardian, phpages_therapy($guardian));

    $this->actingAs($ward)->get(route('guardian.wards.payments', ['ward' => $guardian->id]))->assertNotFound();
});

test('the refusal for a real ward that isn\'t theirs looks exactly like one for an account that doesn\'t exist', function () {
    $guardian = phpages_guardianOf(phpages_minor());
    $stranger = phpages_minor();

    $real = $this->actingAs($guardian)->get(route('guardian.wards.payments', ['ward' => $stranger->id]));
    $missing = $this->actingAs($guardian)->get(route('guardian.wards.payments', ['ward' => 999999]));

    expect($real->status())->toBe(404)->toBe($missing->status());
    expect($real->getContent())->toBe($missing->getContent());
});

test('a bad filter doesn\'t tell a real ward that isn\'t theirs from an account that doesn\'t exist', function (array $query) {
    $guardian = phpages_guardianOf(phpages_minor());
    $stranger = phpages_minor();

    $real = $this->actingAs($guardian)->get(route('guardian.wards.payments', ['ward' => $stranger->id, ...$query]));
    $missing = $this->actingAs($guardian)->get(route('guardian.wards.payments', ['ward' => 999999, ...$query]));

    expect($real->status())->toBe(404)->toBe($missing->status());
    expect($real->getContent())->toBe($missing->getContent());
    $real->assertSessionHasNoErrors();
})->with([
    'a bogus status' => [['status' => 'bogus']],
    'a bad date' => [['from' => 'not-a-date']],
    'to before from' => [['from' => '2026-05-02', 'to' => '2026-05-01']],
]);

test('the guardian\'s view takes the same filters, validated', function () {
    $ward = phpages_minor();
    $guardian = phpages_guardianOf($ward);
    $therapy = phpages_therapy($ward);
    $failed = phpages_pay($ward, $therapy, ['status' => TransactionStatusEnum::failed->value]);
    phpages_pay($ward, $therapy);

    $this->actingAs($guardian)->get(route('guardian.wards.payments', ['ward' => $ward->id, 'status' => 'FAILED']))
        ->assertInertia(fn (AssertableInertia $page) => expect(phpages_ids($page))->toBe([$failed->id]));

    $this->get(route('guardian.wards.payments', ['ward' => $ward->id, 'status' => 'nope']))
        ->assertRedirect(route('guardian.wards.payments', ['ward' => $ward->id]))
        ->assertSessionHasErrors('status');
});

// --- the guardian hub's link ------------------------------------------------------------------------------------------

test('the guardian hub marks a minor ward\'s payments as viewable, an adult ward\'s not', function () {
    $minor = phpages_minor();
    $guardian = phpages_guardianOf($minor);
    $adult = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $adult->id]);

    $rows = collect($this->actingAs($guardian)->getJson(route('api.users.guardianship'))->assertOk()->json('data'))
        ->keyBy(fn ($row) => $row['ward']['id']);

    expect($rows[$minor->id]['paymentsVisible'])->toBeTrue();
    expect($rows[$adult->id]['paymentsVisible'])->toBeFalse();

    // A ward's own view of the guardianship carries no such flag.
    expect($this->actingAs($minor)->getJson(route('api.users.guardianship'))->json('data.0'))->not->toHaveKey('paymentsVisible');
});

// --- seeded demo data ----------------------------------------------------------------------------------------------------

test('the demo seeder gives the client every kind of row and the guardian a viewable ward', function () {
    $this->seed(PaymentHistoryDemoSeeder::class);

    $client = User::query()->where('username', 'payment_history_demo_client')->firstOrFail();
    $guardian = User::query()->where('username', 'payment_history_demo_guardian')->firstOrFail();
    $ward = User::query()->where('username', 'payment_history_demo_ward')->firstOrFail();
    $adultWard = User::query()->where('username', 'payment_history_demo_adult_ward')->firstOrFail();

    $this->actingAs($client)->get(route('payments'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('payments.meta.total', 12));
    $statuses = Transaction::query()->where('user_id', $client->id)->pluck('status')->unique()->sort()->values()->all();
    expect($statuses)->toBe(['ABANDONED', 'FAILED', 'PENDING', 'SUCCESS']);
    expect(Transaction::query()->where('user_id', $client->id)->whereNotNull('organization_id')->count())->toBe(1);
    expect(Refund::query()->whereIn('transaction_id', Transaction::query()->where('user_id', $client->id)->select('id'))->count())->toBe(2);

    // A second person in one test: a fresh session (EndStaleSessions would otherwise sign the switch out).
    $this->flushSession();
    $this->actingAs($guardian)->get(route('guardian.wards.payments', ['ward' => $ward->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('payments.data', 3));
    $this->get(route('guardian.wards.payments', ['ward' => $adultWard->id]))->assertNotFound();

    // Again: nothing doubles up.
    $this->seed(PaymentHistoryDemoSeeder::class);
    expect(User::query()->where('username', 'like', 'payment_history_demo_%')->count())->toBe(5);
});

// An org admin's retainer settlements and payment-method checks are stored with their user_id: still not their spending.
test('an organisation admin\'s own payments page lists only their own spending, not the organisation\'s ledger', function () {
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $admin = User::factory()->adult()->create();
    $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $member = User::factory()->adult()->create();
    phpages_pay($member, phpages_therapy($member), ['organization_id' => $organization->id]);
    Transaction::factory()->create(['user_id' => $admin->id, 'for_type' => Organization::class, 'for_id' => $organization->id]);

    $this->actingAs($admin)->get(route('payments'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('payments.data', 0));
});

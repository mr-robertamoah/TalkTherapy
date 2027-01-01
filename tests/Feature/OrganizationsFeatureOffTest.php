<?php

use App\Actions\Admin\GetCounsellorsForAdminAction;
use App\Actions\Organization\ExpireStaleCompensationRequestsAction;
use App\Actions\Organization\GetCounsellorPractisesWithAction;
use App\Actions\Organization\GetRetainerCoveringOrganizationAction;
use App\Actions\Organization\RecordOrganizationInvoiceLineForSessionAction;
use App\Actions\Organization\SendCompensationRequestExpiryRemindersAction;
use App\Actions\Organization\SettleDueOrganizationInvoicesAction;
use App\Actions\Transaction\ChargeOrganizationForModelAction;
use App\Actions\Transaction\EnsureCanInitiateChargeAction;
use App\Actions\Transaction\EnsureOrganizationCanPayForModelAction;
use App\Actions\Transaction\EnsureStrictPaymentGateSatisfiedAction;
use App\Actions\Transaction\ReconcileStalePendingOrganizationChargesAction;
use App\DTOs\TransactionDTO;
use App\Enums\LinkStateEnum;
use App\Enums\LinkTypeEnum;
use App\Enums\NotificationCategoryEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\PaymentRequiredException;
use App\Exceptions\TransactionException;
use App\Jobs\ProcessOrganizationInvoiceSettlementJob;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Link;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\OrganizationPaymentInstrument;
use App\Models\OrganizationPayout;
use App\Models\PaymentAccessGrant;
use App\Models\Request;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\OrganizationMembershipEndedNotification;
use App\Notifications\OrganizationPayoutStatusNotification;
use App\Support\AdminNavigation;
use App\Support\AdminRequestQueue;
use App\Support\NotificationCenter;
use App\Support\OrganizationsFeature;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;

// SCRUM-600: the key organisation paths with ORGANIZATIONS_ENABLED off -- every route a 404, no organisation UI in the
// shared props, lists or admin area, members paying as individuals, settlement and the other scheduled jobs logged
// no-ops (paused, resumed when switched back on), no organisation notification sent or listed, nothing deleted. The rest
// of the suite runs with the flag on (phpunit.xml).

function ofoOff(): void
{
    config(['organization.enabled' => false]);
}

function ofoAdmin(): User
{
    return User::factory()->has(Administrator::factory())->create();
}

// A client whose organisation's retainer covers their paid, strictly gated therapy with its counsellor.
function ofoRetainerClient(): array
{
    $client = User::factory()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $client->id,
        'counsellor_id' => $counsellor->id,
        'payment_type' => 'PAID',
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 50, 'currency' => 'GHS', 'inPersonAmount' => 60, 'strictPaymentGate' => true],
    ]);
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now(), 'name' => 'Harbour Wellbeing']);
    OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id,
        'counsellor_id' => $counsellor->id,
        'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);
    $member = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $client->id]);
    OrganizationMemberBillingConfig::factory()->create([
        'organization_member_id' => $member->id,
        'mode' => OrganizationMemberBillingModeEnum::retainer->value,
    ]);

    return [$client, $therapy, $organization];
}

// A retainer-covered therapy with an agreed compensation and one held-ready session: [client, session, therapy].
function ofoBillableSession(string $per): array
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $affiliation = OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id,
        'counsellor_id' => $counsellor->id,
        'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);
    OrganizationCounsellorCompensation::factory()->create(['organization_counsellor_id' => $affiliation->id]);
    $client = User::factory()->create();
    $member = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $client->id]);
    OrganizationMemberBillingConfig::factory()->create([
        'organization_member_id' => $member->id,
        'mode' => OrganizationMemberBillingModeEnum::retainer->value,
    ]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $client->id,
        'counsellor_id' => $counsellor->id,
        'payment_type' => 'PAID',
        'payment_data' => ['per' => $per, 'amount' => 100, 'currency' => 'GHS'],
    ]);
    $session = Session::factory()->create(['for_id' => $therapy->id, 'for_type' => Therapy::class, 'payment_type' => 'PAID']);

    return [$client, $session, $therapy];
}

function ofoOrganizationWithOwner(): array
{
    $organization = Organization::factory()->create(['is_provider' => false, 'is_consumer' => true, 'verified_at' => now(), 'self_apply_enabled' => true]);
    $owner = User::factory()->adult()->create();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

    return [$organization, $owner];
}

function ofoMemberInvite(Organization $organization, User $invitee): Request
{
    return Request::unguarded(fn () => Request::create([
        'type' => RequestTypeEnum::organizationMemberInvite->value, 'status' => RequestStatusEnum::pending->value, 'data' => [],
        'for_type' => Organization::class, 'for_id' => $organization->id,
        'from_type' => Organization::class, 'from_id' => $organization->id,
        'to_type' => User::class, 'to_id' => $invitee->id,
    ]));
}

test('the flag is off when ORGANIZATIONS_ENABLED is unset, and the revenue share is a sub-flag of it', function () {
    // Read the config file with the variable genuinely unset (phpunit.xml sets it on for the rest of the suite).
    $saved = [getenv('ORGANIZATIONS_ENABLED'), $_ENV['ORGANIZATIONS_ENABLED'] ?? null, $_SERVER['ORGANIZATIONS_ENABLED'] ?? null];
    putenv('ORGANIZATIONS_ENABLED');
    unset($_ENV['ORGANIZATIONS_ENABLED'], $_SERVER['ORGANIZATIONS_ENABLED']);
    try {
        $config = require base_path('config/organization.php');
    } finally {
        if ($saved[0] !== false) {
            putenv('ORGANIZATIONS_ENABLED='.$saved[0]);
        }
        if ($saved[1] !== null) {
            $_ENV['ORGANIZATIONS_ENABLED'] = $saved[1];
        }
        if ($saved[2] !== null) {
            $_SERVER['ORGANIZATIONS_ENABLED'] = $saved[2];
        }
    }

    expect($config['enabled'])->toBeFalse();

    config(['payments.organization_revenue_share.enabled' => true]);
    expect(OrganizationsFeature::revenueShareEnabled())->toBeTrue();

    ofoOff();
    expect(OrganizationsFeature::enabled())->toBeFalse()
        ->and(OrganizationsFeature::revenueShareEnabled())->toBeFalse();
});

test('every organisation route is a 404 while off, even for an administrator', function () {
    ofoOff();
    $admin = ofoAdmin();

    $routes = collect(RouteFacade::getRoutes()->getRoutes())
        ->filter(fn (Route $route) => in_array('organizations', $route->gatherMiddleware(), true));
    expect($routes->count())->toBeGreaterThan(40);

    $answers = $routes->mapWithKeys(function (Route $route) use ($admin) {
        $uri = preg_replace(['/\{section\??\}/', '/\{[^}]+\}/'], ['charges', '1'], $route->uri());
        $method = collect($route->methods())->reject(fn ($m) => $m === 'HEAD')->first();

        return [$method.' '.$uri => $this->actingAs($admin)->call($method, '/'.$uri)->getStatusCode()];
    });

    expect($answers->reject(fn (int $status) => $status === 404)->all())->toBe([]);
});

test('real organisation pages answer while on and are a 404 while off', function () {
    [$organization, $owner] = ofoOrganizationWithOwner();
    $admin = ofoAdmin();
    $visits = [
        [$owner, route('organizations.dashboard', ['organizationId' => $organization->id])],
        [$owner, route('organizations.members.index', ['organizationId' => $organization->id])],
        [$admin, route('administrator.organizations.show', ['organization' => $organization->id])],
    ];

    foreach ($visits as [$who, $url]) {
        expect($this->actingAs($who)->get($url)->getStatusCode())->toBeIn([200, 302]);
    }

    ofoOff();

    foreach ($visits as [$who, $url]) {
        $this->actingAs($who)->get($url)->assertNotFound();
    }
});

test('switching it back on opens the pages again', function () {
    [, $owner] = ofoOrganizationWithOwner();

    $this->actingAs($owner)->get(route('organizations.mine.dashboard'))->assertOk();

    ofoOff();
    $this->actingAs($owner)->get(route('organizations.mine.dashboard'))->assertNotFound();

    config(['organization.enabled' => true]);
    $this->actingAs($owner)->get(route('organizations.mine.dashboard'))->assertOk();
});

test('pages say organisations are off, and a counsellor has no organisation notification choice', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);

    $this->actingAs($counsellor->user)->get(route('profile.show'))->assertInertia(fn ($page) => $page
        ->where('features.organizations', true)
        ->has('notificationChannels', count(NotificationCategoryEnum::cases())));

    ofoOff();

    $this->actingAs($counsellor->user)->get(route('profile.show'))->assertInertia(fn ($page) => $page
        ->where('features.organizations', false)
        ->has('notificationChannels', count(NotificationCategoryEnum::cases()) - 1)
        ->where('notificationChannels', fn ($channels) => collect($channels)->pluck('key')->doesntContain(NotificationCategoryEnum::organisations->value)));
});

test('the admin area has no organisation items, badges, queue type or filter while off', function () {
    $admin = ofoAdmin();
    $keys = fn () => collect(AdminNavigation::for($admin))->flatMap(fn (array $group) => $group['items'])->pluck('key')->all();

    expect($keys())->toContain('organizations', 'organization-billing')
        ->and(AdminRequestQueue::types())->toContain(RequestTypeEnum::organization->value);

    ofoOff();

    expect($keys())->not->toContain('organizations')->not->toContain('organization-billing')
        ->and(AdminRequestQueue::types())->not->toContain(RequestTypeEnum::organization->value)
        ->and(GetCounsellorsForAdminAction::options())->not->toHaveKey('organisation');

    $this->actingAs($admin)->getJson(route('admin.badges'))->assertOk()
        ->assertJsonMissingPath('badges.organizationVerifications')
        ->assertJsonMissingPath('badges.organizationBilling');

    $this->actingAs($admin)->get(route('administrator'))->assertOk()->assertInertia(fn ($page) => $page
        ->missing('stats.totals.organizations')
        ->missing('stats.periods.month.current.money.organizationShares')
        ->where('toDo', fn ($items) => collect($items)->pluck('key')->intersect(['organizationVerifications', 'organizationBilling'])->isEmpty()));
});

test('a member covered by a retainer pays as an individual while off, and is covered again when it is back on', function () {
    [$client, $therapy] = ofoRetainerClient();

    expect(GetRetainerCoveringOrganizationAction::new()->execute($therapy, $client)?->name)->toBe('Harbour Wellbeing');

    ofoOff();

    expect(GetRetainerCoveringOrganizationAction::new()->execute($therapy, $client))->toBeNull()
        ->and(fn () => EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy, $client))->toThrow(PaymentRequiredException::class);

    config(['organization.enabled' => true]);
    expect(fn () => EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy, $client))->not->toThrow(PaymentRequiredException::class);
});

test('the therapy page says nothing about an organisation covering it while off', function () {
    [$client, $therapy] = ofoRetainerClient();
    // Not strictly gated, so the page opens without a payment either way.
    $therapy->update(['payment_data' => [...$therapy->payment_data, 'strictPaymentGate' => false]]);

    $this->actingAs($client)->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn ($page) => $page->where('therapy.orgRetainerCoverage.organizationName', 'Harbour Wellbeing'));

    ofoOff();

    $this->actingAs($client)->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn ($page) => $page->where('therapy.orgRetainerCoverage', null));
});

test('an organisation is never asked to pay while off', function () {
    [$client, $therapy, $organization] = ofoRetainerClient();
    ofoOff();

    $dto = TransactionDTO::new()->fromArray(['user' => $client, 'for' => $therapy, 'organizationId' => $organization->id, 'organization' => $organization]);

    expect(fn () => EnsureOrganizationCanPayForModelAction::new()->execute($dto))->toThrow(TransactionException::class);
});

test('a session held while off is billed to no organisation', function () {
    [, $session] = ofoBillableSession('PER_SESSION');
    ofoOff();

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(OrganizationInvoiceLine::query()->count())->toBe(0);

    // The same session is billed with organisations on (the setup really is covered).
    config(['organization.enabled' => true]);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(OrganizationInvoiceLine::query()->count())->toBe(1);
});

test('a member who paid for the session themselves is never billed to the organisation', function (string $per, string $proof) {
    [$client, $session, $therapy] = ofoBillableSession($per);
    $payable = $per === 'PER_THERAPY' ? $therapy : $session;

    if ($proof === 'payment') {
        Transaction::factory()->create(['user_id' => $client->id, 'for_type' => $payable::class, 'for_id' => $payable->id, 'status' => TransactionStatusEnum::success->value]);
    } else {
        PaymentAccessGrant::factory()->create(['user_id' => $client->id, 'for_type' => $payable::class, 'for_id' => $payable->id]);
    }

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(OrganizationInvoiceLine::query()->count())->toBe(0);
})->with([
    'per session, paid' => ['PER_SESSION', 'payment'],
    'per session, access granted' => ['PER_SESSION', 'grant'],
    'per therapy, paid' => ['PER_THERAPY', 'payment'],
    'per therapy, access granted' => ['PER_THERAPY', 'grant'],
]);

test('an access grant whose payment is no longer successful doesn\'t stop the organisation being billed', function () {
    [$client, $session] = ofoBillableSession('PER_SESSION');
    $payment = Transaction::factory()->create(['user_id' => $client->id, 'for_type' => Session::class, 'for_id' => $session->id, 'status' => TransactionStatusEnum::failed->value]);
    PaymentAccessGrant::factory()->create(['user_id' => $client->id, 'for_type' => Session::class, 'for_id' => $session->id, 'transaction_id' => $payment->id]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(OrganizationInvoiceLine::query()->where('user_id', $client->id)->count())->toBe(1);
});

test('switching back on after a member paid for their therapy themselves bills the organisation nothing for it', function () {
    [$client, $session, $therapy] = ofoBillableSession('PER_THERAPY');
    ofoOff();
    Transaction::factory()->create(['user_id' => $client->id, 'for_type' => Therapy::class, 'for_id' => $therapy->id, 'status' => TransactionStatusEnum::success->value]);

    config(['organization.enabled' => true]);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(OrganizationInvoiceLine::query()->count())->toBe(0);
});

test('a pending organisation charge is still looked up while off', function () {
    $charge = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id])->id,
        'organization_id' => Organization::factory()->create()->id,
        'amount' => 5000, 'currency' => 'GHS',
        'reference' => ChargeOrganizationForModelAction::REFERENCE_PREFIX.Str::uuid(),
        'status' => TransactionStatusEnum::pending->value,
        'created_at' => now()->subHour(),
    ]);
    Http::fake(['*/transaction/verify/*' => Http::response(['status' => true, 'data' => [
        'status' => 'success', 'amount' => 5000, 'currency' => 'GHS', 'gateway_response' => 'Approved',
    ]])]);
    ofoOff();

    $counts = ReconcileStalePendingOrganizationChargesAction::new()->execute();

    expect($charge->fresh()->status)->toBe(TransactionStatusEnum::success->value)
        ->and($counts['resolved'])->toBe(1);
});

test('a member can\'t start their own payment while their organisation\'s charge for it is pending', function () {
    [$client, $therapy] = ofoRetainerClient();
    $therapy->update(['payment_data' => [...$therapy->payment_data, 'strictPaymentGate' => false]]);
    $dto = fn () => TransactionDTO::new()->fromArray(['user' => $client, 'for' => $therapy->fresh()]);

    expect(fn () => EnsureCanInitiateChargeAction::new()->execute($dto()))->not->toThrow(TransactionException::class);

    $pending = Transaction::factory()->create([
        'user_id' => $client->id, 'for_type' => Therapy::class, 'for_id' => $therapy->id,
        'organization_id' => Organization::query()->value('id'),
        'reference' => ChargeOrganizationForModelAction::REFERENCE_PREFIX.Str::uuid(),
        'status' => TransactionStatusEnum::pending->value,
    ]);
    ofoOff();

    expect(fn () => EnsureCanInitiateChargeAction::new()->execute($dto()))
        ->toThrow(TransactionException::class, __('payments.errors.organisation_charge_pending'));

    // Past the point the reconciliation hands it to an administrator, it no longer blocks the member.
    $pending->forceFill(['created_at' => now()->subHours(config('organization.stale_charge_alert_after_hours'))->subMinute()])->save();
    expect(fn () => EnsureCanInitiateChargeAction::new()->execute($dto()))->not->toThrow(TransactionException::class);

    $pending->forceFill(['created_at' => now(), 'status' => TransactionStatusEnum::failed->value])->save();
    expect(fn () => EnsureCanInitiateChargeAction::new()->execute($dto()))->not->toThrow(TransactionException::class);
});

test('an organisation payout email sent while off has no link to the organisation\'s dashboard', function () {
    [$organization, $owner] = ofoOrganizationWithOwner();
    $payout = OrganizationPayout::factory()->create(['organization_id' => $organization->id]);
    $notification = new OrganizationPayoutStatusNotification($payout);

    expect($notification->toMail($owner)->actionUrl)->not->toBeNull()
        ->and(OrganizationPayoutStatusNotification::present($notification->toArray($owner))->url)->not->toBeNull();

    ofoOff();

    expect($notification->toMail($owner)->actionUrl)->toBeNull()
        ->and(OrganizationPayoutStatusNotification::present($notification->toArray($owner))->url)->toBeNull();
});

test('settlement is paused while off -- the invoice stays open -- and resumes when it is back on', function () {
    Bus::fake();
    Log::spy();
    [$organization] = ofoOrganizationWithOwner();
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);
    $invoice = OrganizationInvoice::factory()->create([
        'organization_id' => $organization->id,
        'status' => OrganizationInvoiceStatusEnum::open->value,
        'period_end' => now()->subDay()->toDateString(),
    ]);
    OrganizationInvoiceLine::factory()->create(['organization_invoice_id' => $invoice->id]);

    ofoOff();
    SettleDueOrganizationInvoicesAction::new()->execute();

    expect($invoice->fresh()->status)->toBe(OrganizationInvoiceStatusEnum::open->value);
    Bus::assertNotDispatched(ProcessOrganizationInvoiceSettlementJob::class);
    Log::shouldHaveReceived('info')->with(Mockery::any(), ['job' => 'settle-due-organization-invoices'])->once();

    config(['organization.enabled' => true]);
    SettleDueOrganizationInvoicesAction::new()->execute();

    expect($invoice->fresh()->status)->toBe(OrganizationInvoiceStatusEnum::pending->value);
    Bus::assertDispatched(ProcessOrganizationInvoiceSettlementJob::class);
});

test('each organisation scheduled job is a logged no-op while off', function (string $action, string $job) {
    Log::spy();
    ofoOff();

    $action::new()->execute();

    Log::shouldHaveReceived('info')->with(Mockery::any(), ['job' => $job])->once();
})->with([
    'compensation expiry reminders' => [SendCompensationRequestExpiryRemindersAction::class, 'compensation-request-expiry-reminders'],
    'compensation request expiry' => [ExpireStaleCompensationRequestsAction::class, 'expire-stale-compensation-requests'],
    'invoice settlement' => [SettleDueOrganizationInvoicesAction::class, 'settle-due-organization-invoices'],
]);

test('no organisation notification is sent while off, and ones already sent are hidden until it is back on', function () {
    [$organization] = ofoOrganizationWithOwner();
    $member = User::factory()->create();

    $member->notifyNow(new OrganizationMembershipEndedNotification($organization));
    expect($member->notifications()->count())->toBe(1)
        ->and(NotificationCenter::unreadCount($member))->toBe(1);

    ofoOff();
    $member->notifyNow(new OrganizationMembershipEndedNotification($organization));

    expect($member->notifications()->count())->toBe(1)
        ->and(NotificationCenter::unreadCount($member))->toBe(0);

    config(['organization.enabled' => true]);
    expect(NotificationCenter::unreadCount($member))->toBe(1);
});

test('every organisation notification is either stopped by the switch or explicitly sent anyway', function () {
    $classes = collect(glob(app_path('Notifications/Organization*.php')))
        ->map(fn (string $path) => 'App\\Notifications\\'.basename($path, '.php'))
        ->all();

    expect($classes)->not->toBeEmpty()
        ->and(array_diff($classes, [...OrganizationsFeature::NOTIFICATIONS, ...OrganizationsFeature::SENT_EVEN_WHILE_OFF]))->toBe([])
        ->and(array_intersect(OrganizationsFeature::NOTIFICATIONS, OrganizationsFeature::SENT_EVEN_WHILE_OFF))->toBe([]);
});

test('a notification about money already moved is still sent while off', function () {
    [$organization] = ofoOrganizationWithOwner();
    $admin = $organization->admins()->first();
    ofoOff();

    expect(app('events')->until(new NotificationSending($admin, new ReflectionClass(OrganizationPayoutStatusNotification::class)->newInstanceWithoutConstructor(), 'mail')))->not->toBeFalse()
        ->and(app('events')->until(new NotificationSending($admin, new OrganizationMembershipEndedNotification($organization), 'mail')))->toBeFalse();
});

test('organisation requests are neither listed nor answerable while off, and are kept', function () {
    [$organization] = ofoOrganizationWithOwner();
    $invitee = User::factory()->adult()->create();
    $invite = ofoMemberInvite($organization, $invitee);

    $this->actingAs($invitee)->getJson(route('requests.get'))->assertOk()->assertJsonPath('data.0.id', $invite->id);

    ofoOff();

    $this->actingAs($invitee)->getJson(route('requests.get'))->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($invitee)->getJson(route('requests.pending_count'))->assertOk()->assertJsonPath('count', 0);
    $this->actingAs($invitee)->postJson(route('requests.respond', ['requestId' => $invite->id]), ['response' => 'accepted'])->assertStatus(422);

    expect($invite->fresh()->status)->toBe(RequestStatusEnum::pending->value)
        ->and(OrganizationMember::query()->where('user_id', $invitee->id)->exists())->toBeFalse();
});

test('an organisation join link works as if it were not there while off', function () {
    [$organization, $owner] = ofoOrganizationWithOwner();
    $applicant = User::factory()->adult()->create();
    $link = Link::unguarded(fn () => Link::create([
        'uuid' => (string) Str::uuid(), 'type' => LinkTypeEnum::organizationSelfApply->value, 'state' => LinkStateEnum::active->value,
        'addedby_type' => User::class, 'addedby_id' => $owner->id, 'for_type' => Organization::class, 'for_id' => $organization->id,
    ]));

    ofoOff();

    $this->actingAs($applicant)->get("/links/{$link->uuid}")->assertRedirect(route('home'));
    $this->actingAs($applicant)->postJson("/api/links/{$link->uuid}/join")->assertStatus(422);
    $this->actingAs($owner)->postJson(route('api.links.create'), [
        'type' => LinkTypeEnum::organizationSelfApply->value, 'addedbyType' => 'User', 'addedbyId' => $owner->id,
        'forType' => 'Organization', 'forId' => $organization->id,
    ])->assertNotFound();

    expect(Request::query()->whereFor($organization)->exists())->toBeFalse()
        ->and($link->fresh()->state)->toBe(LinkStateEnum::active->value);
});

test('a counsellor is never said to practise with an organisation while off', function () {
    config(['payments.organization_revenue_share.enabled' => true]);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    ofoOff();

    expect(GetCounsellorPractisesWithAction::new()->execute($counsellor))->toBeNull()
        ->and(GetCounsellorPractisesWithAction::new()->forPayable(Therapy::factory()->create(['counsellor_id' => $counsellor->id])))->toBe([]);
});

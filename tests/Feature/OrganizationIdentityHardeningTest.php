<?php

use App\Actions\Organization\EnsureCanChangeOrganizationIdentityAction;
use App\Actions\Organization\Payout\GetOrganizationPayoutHoldAction;
use App\Actions\Organization\PayoutAccount\ReviewOrganizationPayoutAccountAction;
use App\Actions\Organization\UpdateOrganizationAction;
use App\DTOs\OrganizationDTO;
use App\DTOs\UpdateUserDTO;
use App\Enums\AdministratorTypeEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Exceptions\OrganizationException;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorPayoutAccount;
use App\Models\Organization;
use App\Models\OrganizationAdminEvent;
use App\Models\OrganizationContactEmailEvent;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use App\Models\User;
use App\Notifications\OrganizationContactEmailChangedNotification;
use App\Notifications\OrganizationIdentityChangedNotification;
use App\Notifications\OrganizationPayoutAccountAwaitingReviewNotification;
use App\Notifications\OrganizationPayoutAccountChangedForFormerContactNotification;
use App\Notifications\OrganizationPayoutAccountChangedNotification;
use App\Notifications\OrganizationRosterChangedNotification;
use App\Services\UserService;
use App\Support\PayoutRecipientFingerprint;
use Database\Seeders\OrganizationIdentityHardeningDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

// SCRUM-553: organisation identity hardening -- only an owner changes the legal name or registration number, and on a
// verified organisation that sends the payout account back for review (event + notifications); roster changes are
// recorded, shown on the review, and lock payout account changes for 72 hours after a removal or demotion; the review
// flags a Paystack account also used by another organisation or a counsellor. Helpers are file-local, oih-prefixed.

const OIH_ACCOUNT_NUMBER = '0553553553';

function oihUser(): User
{
    return User::factory()->adult()->create(['email_verified_at' => now()]);
}

function oihPlatformAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(['email_verified_at' => now()]);
}

// A provider with an owner and a (non-owner) admin; verified unless told otherwise.
function oihOrganization(array $attributes = []): array
{
    $organization = Organization::factory()->create([
        'legal_name' => 'Oih Clinic Ltd', 'registration_number' => 'OIH-'.fake()->unique()->numerify('#####'),
        'email' => 'oih.clinic@example.com', 'is_provider' => true, 'verified_at' => now()->subMonth(), ...$attributes,
    ]);
    $owner = oihUser();
    $admin = oihUser();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);

    return [$organization, $owner, $admin];
}

function oihAccount(Organization $organization, array $attributes = []): OrganizationPayoutAccount
{
    return OrganizationPayoutAccount::factory()->approved(now()->subDays(5))->create([
        'organization_id' => $organization->id, 'revision' => 2, 'created_by_id' => $organization->admins()->wherePivot('role', 'OWNER')->value('users.id'), ...$attributes,
    ]);
}

function oihUpdate($test, User $user, Organization $organization, array $data)
{
    return $test->actingAs($user)->patch(route('organizations.update', ['organizationId' => $organization->id]), $data);
}

function oihCounsellorAccount(array $attributes = []): CounsellorPayoutAccount
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()]);

    return CounsellorPayoutAccount::factory()->create(['counsellor_id' => $counsellor->id, ...$attributes]);
}

// A roster event at a given time (created_at is never mass-assigned in the app: forceCreate, for tests only).
function oihEvent(Organization $organization, string $action, User $subject, ?User $actor, ?string $from, ?string $to, $at): OrganizationAdminEvent
{
    return OrganizationAdminEvent::query()->forceCreate([
        'organization_id' => $organization->id, 'action' => $action, 'user_id' => $subject->id, 'actor_id' => $actor?->id,
        'from_role' => $from, 'to_role' => $to, 'created_at' => $at,
    ]);
}

function oihFakePaystack(string $recipientCode): void
{
    Http::fake([
        '*/bank/resolve*' => Http::response(['status' => true, 'data' => ['account_number' => OIH_ACCOUNT_NUMBER, 'account_name' => 'Oih Clinic Ltd']], 200),
        '*/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => $recipientCode, 'details' => ['bank_name' => 'Oih Bank']]], 200),
    ]);
}

function oihSetAccount($test, User $owner, Organization $organization)
{
    return $test->actingAs($owner)->post(route('organizations.payout_account.store', ['organizationId' => $organization->id]), [
        'type' => 'NUBAN', 'accountNumber' => OIH_ACCOUNT_NUMBER, 'bankCode' => '057', 'currency' => 'GHS',
    ]);
}

// The admin review list's rows.
function oihReviewRows($test, User $platformAdmin): array
{
    $rows = null;
    $test->actingAs($platformAdmin)->get(route('administrator.payouts', ['tab' => 'accounts']))
        ->assertInertia(function (AssertableInertia $page) use (&$rows) {
            $rows = $page->toArray()['props']['organizationPayoutAccounts']['data'];
        });

    return $rows;
}

beforeEach(function () {
    config(['payments.organization_revenue_share.enabled' => true, 'payments.organization_payout_account.usable_after_hours' => 72]);
    Notification::fake();
});

// ---- AC1: only an owner changes the legal identity ----

test('an admin who is not an owner cannot change the legal name or registration number', function (array $change) {
    [$organization, , $admin] = oihOrganization();
    $before = $organization->only('legal_name', 'registration_number');

    oihUpdate($this, $admin, $organization, $change)->assertSessionHasErrors(['alert' => EnsureCanChangeOrganizationIdentityAction::MESSAGE]);
    oihUpdate($this, $admin, $organization, $change + ['description' => 'Smuggled'])->assertSessionHasErrors('alert');

    expect($organization->fresh()->only('legal_name', 'registration_number'))->toBe($before)
        ->and($organization->fresh()->description)->not->toBe('Smuggled')
        ->and(OrganizationPayoutAccountEvent::query()->count())->toBe(0);
    $this->actingAs($admin)->patchJson(route('organizations.update', ['organizationId' => $organization->id]), $change)->assertForbidden();
})->with([
    'legal name' => [['legalName' => 'Someone Else Personally']],
    'registration number' => [['registrationNumber' => 'OIH-NEW-1']],
]);

test('an admin still edits the rest of the profile, sending the identity fields unchanged as the form does', function () {
    [$organization, , $admin] = oihOrganization();
    $account = oihAccount($organization);

    oihUpdate($this, $admin, $organization, [
        'name' => 'Renamed Display', 'description' => 'Updated', 'legalName' => 'Oih Clinic Ltd', 'registrationNumber' => $organization->registration_number,
    ])->assertSessionHasNoErrors();

    expect($organization->fresh()->only('name', 'description'))->toBe(['name' => 'Renamed Display', 'description' => 'Updated'])
        ->and($account->fresh()->status)->toBe(OrganizationPayoutAccountStatusEnum::approved->value)
        ->and($account->fresh()->revision)->toBe(2);
    Notification::assertNothingSent();
});

test('an owner changing the legal name of a verified organisation sends its approved account back for review and holds payouts', function () {
    [$organization, $owner, $admin] = oihOrganization();
    $account = oihAccount($organization);
    $platformAdmin = oihPlatformAdmin();
    expect(GetOrganizationPayoutHoldAction::new()->execute($organization, $account))->toBeNull();

    oihUpdate($this, $owner, $organization, ['legalName' => 'Oih Holdings Ltd', 'email' => 'new.contact@example.com'])->assertSessionHasNoErrors();

    $account->refresh();
    expect($organization->fresh()->legal_name)->toBe('Oih Holdings Ltd')
        ->and($account->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value)
        ->and($account->revision)->toBe(3)
        ->and($account->reviewed_at)->toBeNull()
        ->and($account->usable_from)->toBeNull()
        ->and(GetOrganizationPayoutHoldAction::new()->execute($organization->fresh(), $account))->toBe(GetOrganizationPayoutHoldAction::ACCOUNT_NOT_APPROVED);

    expect(OrganizationPayoutAccountEvent::query()->sole())
        ->action->toBe(OrganizationPayoutAccountEvent::IDENTITY_CHANGED)
        ->actor_id->toBe($owner->id)
        ->revision->toBe(3)
        ->legal_name->toBe('Oih Holdings Ltd')
        ->reason->toBe('Legal name changed from "Oih Clinic Ltd" to "Oih Holdings Ltd".');

    Notification::assertSentTo([$owner, $admin], OrganizationIdentityChangedNotification::class, function ($notification, $channels) use ($owner) {
        $entry = OrganizationIdentityChangedNotification::present($notification->toArray($owner));

        return $channels === ['database', 'mail'] && str_contains($entry->message, '"Oih Clinic Ltd" to "Oih Holdings Ltd"')
            && str_contains($entry->message, 'payout account is being reviewed again');
    });
    // The old contact email and the new one are both told.
    $addresses = collect(Notification::sentNotifications()[AnonymousNotifiable::class] ?? [])->flatten(2)->pluck('notifiable.routes.mail')->all();
    expect($addresses)->toContain('oih.clinic@example.com')->toContain('new.contact@example.com');
    Notification::assertSentTo($platformAdmin, OrganizationPayoutAccountAwaitingReviewNotification::class, fn ($notification) => $notification->toArray($platformAdmin)['sentBackBecause'] === 'identity_changed');
});

test('an owner changing the registration number of a verified organisation does the same', function () {
    [$organization, $owner] = oihOrganization();
    $account = oihAccount($organization);
    $old = $organization->registration_number;

    oihUpdate($this, $owner, $organization, ['registrationNumber' => 'OIH-CHANGED'])->assertSessionHasNoErrors();

    expect($account->fresh()->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value)
        ->and(OrganizationPayoutAccountEvent::query()->sole()->reason)->toBe("Registration number changed from \"{$old}\" to \"OIH-CHANGED\".");
    Notification::assertSentTo($owner, OrganizationIdentityChangedNotification::class);
});

test('a pending account gets a new revision, so a review opened before the change is refused', function () {
    [$organization, $owner] = oihOrganization();
    $account = oihAccount($organization, ['status' => OrganizationPayoutAccountStatusEnum::pendingReview->value, 'reviewed_at' => null, 'usable_from' => null]);
    $platformAdmin = oihPlatformAdmin();

    oihUpdate($this, $owner, $organization, ['legalName' => 'Oih Holdings Ltd'])->assertSessionHasNoErrors();

    expect($account->fresh()->revision)->toBe(3);
    $this->actingAs($platformAdmin)->post(route('admin.organization_payout_accounts.review', ['accountId' => $account->id]), ['decision' => 'approve', 'revision' => 2])
        ->assertSessionHasErrors('alert');
    expect($account->fresh()->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value);
    // Already in the administrators' list: not announced again.
    Notification::assertNotSentTo($platformAdmin, OrganizationPayoutAccountAwaitingReviewNotification::class);
});

test('a verified organisation without an account still records and announces the change; a rejected account stays rejected', function () {
    [$organization, $owner] = oihOrganization();
    oihUpdate($this, $owner, $organization, ['legalName' => 'Oih Holdings Ltd'])->assertSessionHasNoErrors();
    expect(OrganizationPayoutAccountEvent::query()->sole()->only('action', 'revision', 'masked_account_number'))
        ->toBe(['action' => 'identity_changed', 'revision' => null, 'masked_account_number' => null]);
    Notification::assertSentTo($owner, OrganizationIdentityChangedNotification::class, fn ($n) => $n->toArray($owner)['payoutAccountSentForReview'] === false);

    [$other, $otherOwner] = oihOrganization();
    $rejected = oihAccount($other, ['status' => OrganizationPayoutAccountStatusEnum::rejected->value, 'usable_from' => null, 'rejection_reason' => 'No']);
    oihUpdate($this, $otherOwner, $other, ['legalName' => 'Oih Other Ltd'])->assertSessionHasNoErrors();
    expect($rejected->fresh()->only('status', 'revision'))->toBe(['status' => 'REJECTED', 'revision' => 2]);
});

test('on an unverified organisation only an owner may change it, and nothing is recorded or announced', function () {
    [$organization, $owner, $admin] = oihOrganization(['verified_at' => null]);

    oihUpdate($this, $admin, $organization, ['legalName' => 'Nope Ltd'])->assertSessionHasErrors('alert');
    oihUpdate($this, $owner, $organization, ['legalName' => 'Setup Ltd'])->assertSessionHasNoErrors();

    expect($organization->fresh()->legal_name)->toBe('Setup Ltd')
        ->and(OrganizationPayoutAccountEvent::query()->count())->toBe(0);
    Notification::assertNothingSent();
});

test('the owner rule is checked again under the lock (an owner demoted after the first check is refused)', function () {
    [$organization, $owner] = oihOrganization();
    $dto = OrganizationDTO::new()->fromArray(['user' => $owner, 'organization' => $organization, 'legalName' => 'Raced Ltd']);
    $organization->admins()->updateExistingPivot($owner->id, ['role' => OrganizationAdminRoleEnum::admin->value]);

    expect(fn () => UpdateOrganizationAction::new()->execute($dto))->toThrow(OrganizationException::class, EnsureCanChangeOrganizationIdentityAction::MESSAGE);
    expect($organization->fresh()->legal_name)->toBe('Oih Clinic Ltd');
});

// ---- AC2: roster changes ----

test('adding, re-roling and removing an owner or admin is recorded, append-only', function () {
    [$organization, $owner, $admin] = oihOrganization();
    $newcomer = oihUser();

    $this->actingAs($owner)->postJson(route('organizations.admins.store', ['organizationId' => $organization->id]), ['userId' => $newcomer->id, 'role' => 'ADMIN'])->assertSuccessful();
    $this->actingAs($owner)->patchJson(route('organizations.admins.update', ['organizationId' => $organization->id, 'userId' => $newcomer->id]), ['role' => 'OWNER'])->assertSuccessful();
    $this->actingAs($owner)->patchJson(route('organizations.admins.update', ['organizationId' => $organization->id, 'userId' => $newcomer->id]), ['role' => 'OWNER'])->assertSuccessful();
    $this->actingAs($owner)->deleteJson(route('organizations.admins.destroy', ['organizationId' => $organization->id, 'userId' => $admin->id]))->assertSuccessful();

    $events = OrganizationAdminEvent::query()->orderBy('id')->get()->map->only('action', 'user_id', 'actor_id', 'from_role', 'to_role')->all();
    expect($events)->toBe([
        ['action' => 'added', 'user_id' => $newcomer->id, 'actor_id' => $owner->id, 'from_role' => null, 'to_role' => 'ADMIN'],
        ['action' => 'role_changed', 'user_id' => $newcomer->id, 'actor_id' => $owner->id, 'from_role' => 'ADMIN', 'to_role' => 'OWNER'],
        ['action' => 'removed', 'user_id' => $admin->id, 'actor_id' => $owner->id, 'from_role' => 'ADMIN', 'to_role' => null],
    ]);

    $event = OrganizationAdminEvent::query()->first();
    expect(fn () => $event->update(['action' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => $event->delete())->toThrow(LogicException::class)
        ->and(fn () => DB::table('organization_admin_events')->where('id', $event->id)->update(['action' => 'x']))->toThrow(Exception::class);
});

test('creating an organisation records its first owner', function () {
    $creator = oihUser();

    $this->actingAs($creator)->postJson(route('organizations.store'), ['name' => 'Oih New', 'registrationNumber' => 'OIH-CREATE-1', 'isProvider' => true, 'isConsumer' => false])->assertSuccessful();

    expect(OrganizationAdminEvent::query()->sole()->only('action', 'user_id', 'to_role'))->toBe(['action' => 'added', 'user_id' => $creator->id, 'to_role' => 'OWNER']);
});

test('for 72 hours after an admin is removed the payout account cannot be set, with when to try again', function () {
    oihFakePaystack('RCP_oih_cooldown');
    [$organization, $owner, $admin] = oihOrganization();
    $this->actingAs($owner)->deleteJson(route('organizations.admins.destroy', ['organizationId' => $organization->id, 'userId' => $admin->id]))->assertSuccessful();

    $this->travel(71)->hours();
    oihSetAccount($this, $owner, $organization)->assertSessionHasErrors('alert');
    expect(session('errors')->first('alert'))->toContain('removed or demoted')->toContain('try again from '.now()->addHour()->utc()->format('j M Y'));
    expect(OrganizationPayoutAccount::query()->count())->toBe(0);
    Http::assertNothingSent();

    $this->actingAs($owner)->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('payoutAccount.canEdit', false)->whereType('payoutAccount.changeBlockedUntil', 'string'));

    $this->travel(2)->hours();
    oihSetAccount($this, $owner, $organization)->assertSessionHasNoErrors();
    expect(OrganizationPayoutAccount::query()->sole()->recipient_code)->toBe('RCP_oih_cooldown');
});

test('demoting an owner starts the 72 hours too; adding someone or promoting an admin does not', function () {
    oihFakePaystack('RCP_oih_promote');
    [$organization, $owner, $admin] = oihOrganization();
    $this->actingAs($owner)->postJson(route('organizations.admins.store', ['organizationId' => $organization->id]), ['userId' => oihUser()->id])->assertSuccessful();
    $this->actingAs($owner)->patchJson(route('organizations.admins.update', ['organizationId' => $organization->id, 'userId' => $admin->id]), ['role' => 'OWNER'])->assertSuccessful();

    oihSetAccount($this, $owner, $organization)->assertSessionHasNoErrors();

    $this->actingAs($owner)->patchJson(route('organizations.admins.update', ['organizationId' => $organization->id, 'userId' => $admin->id]), ['role' => 'ADMIN'])->assertSuccessful();
    oihSetAccount($this, $owner, $organization)->assertSessionHasErrors('alert');
});

test('the review shows roster changes since the last approval or verification, at least 90 days back, removals flagged', function () {
    [$organization, $owner, $admin] = oihOrganization(['verified_at' => now()->subDays(200)]);
    oihAccount($organization, ['status' => OrganizationPayoutAccountStatusEnum::pendingReview->value, 'usable_from' => null]);
    $old = oihUser();
    oihEvent($organization, 'removed', $old, $owner, 'OWNER', null, now()->subDays(150));
    oihEvent($organization, 'added', $old, $owner, null, 'ADMIN', now()->subDays(250));
    oihEvent($organization, 'removed', $admin, $owner, 'ADMIN', null, now()->subDays(10));
    oihEvent($organization, 'added', $old, $owner, null, 'ADMIN', now()->subDays(5));

    $row = oihReviewRows($this, oihPlatformAdmin())[0];

    // Since verification (200 days ago): the one 250 days ago is left out.
    expect($row['rosterChanges'])->toHaveCount(3)
        ->and(substr($row['rosterSince'], 0, 10))->toBe(now()->subDays(200)->toDateString())
        ->and(collect($row['rosterChanges'])->firstWhere('person', $admin->name))->toMatchArray(['action' => 'removed', 'fromRole' => 'ADMIN', 'by' => $owner->name, 'startsCooldown' => true])
        ->and(collect($row['rosterChanges'])->firstWhere('action', 'added'))->toMatchArray(['person' => $old->name, 'toRole' => 'ADMIN', 'startsCooldown' => false]);

    // After an approval 30 days ago, the window is the floor: the last 90 days.
    OrganizationPayoutAccountEvent::query()->forceCreate(['organization_id' => $organization->id, 'action' => 'approved', 'created_at' => now()->subDays(30)]);
    $row = oihReviewRows($this, oihPlatformAdmin())[0];
    expect($row['rosterChanges'])->toHaveCount(2)
        ->and(substr($row['rosterSince'], 0, 10))->toBe(now()->subDays(90)->toDateString());
});

// ---- AC3: the same Paystack account used elsewhere ----

test('the review flags an account also used by another organisation and by a counsellor -- counts only, nothing about them', function () {
    $fingerprint = PayoutRecipientFingerprint::make('057', OIH_ACCOUNT_NUMBER);
    [$organization] = oihOrganization();
    $account = oihAccount($organization, ['status' => OrganizationPayoutAccountStatusEnum::pendingReview->value, 'usable_from' => null, 'recipient_code' => 'RCP_oih_mine', 'recipient_fingerprint' => $fingerprint]);
    [$other] = oihOrganization(['name' => 'Oih Secret Other Org', 'legal_name' => 'Oih Secret Other Ltd']);
    oihAccount($other, ['recipient_code' => 'RCP_oih_secret_other', 'recipient_fingerprint' => $fingerprint, 'account_name' => 'Oih Secret Holder']);
    // A legacy row without a fingerprint, matched by Paystack's recipient code.
    [$legacy] = oihOrganization();
    oihAccount($legacy, ['recipient_code' => 'RCP_oih_mine', 'recipient_fingerprint' => null]);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create(['firstName' => 'Secretcounsellor'])]);
    CounsellorPayoutAccount::factory()->create(['counsellor_id' => $counsellor->id, 'recipient_code' => 'RCP_oih_counsellor', 'recipient_fingerprint' => $fingerprint, 'account_name' => 'Oih Counsellor Holder']);
    // Not the same account: a different number at the same bank.
    oihCounsellorAccount(['recipient_fingerprint' => PayoutRecipientFingerprint::make('057', '0000000001')]);

    $rows = collect(oihReviewRows($this, oihPlatformAdmin()))->keyBy('id');

    expect($rows[$account->id]['sharedWith'])->toBe(['organizations' => 2, 'counsellors' => 1]);
    $json = json_encode($rows[$account->id]);
    expect($json)->not->toContain('Oih Secret')->not->toContain('Secretcounsellor')->not->toContain('RCP_oih')
        ->not->toContain('Counsellor Holder')->not->toContain($fingerprint)->not->toContain(OIH_ACCOUNT_NUMBER);
});

test('an account nobody else uses is not flagged', function () {
    [$organization] = oihOrganization();
    oihAccount($organization, ['status' => OrganizationPayoutAccountStatusEnum::pendingReview->value, 'usable_from' => null, 'recipient_fingerprint' => PayoutRecipientFingerprint::make('057', '1111111111')]);

    expect(oihReviewRows($this, oihPlatformAdmin())[0]['sharedWith'])->toBe(['organizations' => 0, 'counsellors' => 0]);
});

test('setting a payout account stores a keyed fingerprint, never the number; counsellors get one too', function () {
    oihFakePaystack('RCP_oih_set');
    [$organization, $owner] = oihOrganization();

    oihSetAccount($this, $owner, $organization)->assertSessionHasNoErrors();

    $stored = OrganizationPayoutAccount::query()->sole()->recipient_fingerprint;
    expect($stored)->toBe(PayoutRecipientFingerprint::make('057', OIH_ACCOUNT_NUMBER))
        ->and($stored)->toHaveLength(64)
        ->and($stored)->not->toBe(hash('sha256', '057|'.OIH_ACCOUNT_NUMBER))
        ->and(PayoutRecipientFingerprint::make(' 057 ', '0553-553-553'))->toBe($stored)
        ->and(OrganizationPayoutAccount::query()->sole()->toArray())->not->toHaveKey('recipient_fingerprint');
});

test('the backfill asks Paystack for old rows, fills only those without a fingerprint, and exits non-zero when any were skipped', function () {
    Http::fake([
        '*/transferrecipient/RCP_oih_old_org' => Http::response(['status' => true, 'data' => ['details' => ['account_number' => OIH_ACCOUNT_NUMBER, 'bank_code' => '057']]], 200),
        '*/transferrecipient/RCP_oih_old_counsellor' => Http::response(['status' => true, 'data' => ['details' => ['account_number' => OIH_ACCOUNT_NUMBER, 'bank_code' => '057']]], 200),
        '*/transferrecipient/*' => Http::response(['status' => false], 500),
    ]);
    [$organization] = oihOrganization();
    $old = oihAccount($organization, ['recipient_code' => 'RCP_oih_old_org', 'recipient_fingerprint' => null, 'updated_at' => now()->subDays(3)]);
    $counsellorAccount = oihCounsellorAccount(['recipient_code' => 'RCP_oih_old_counsellor']);
    $unreachable = oihCounsellorAccount(['recipient_code' => 'RCP_oih_unreachable']);
    $done = oihCounsellorAccount(['recipient_code' => 'RCP_oih_done', 'recipient_fingerprint' => str_repeat('a', 64)]);
    $updatedAt = $old->fresh()->updated_at;

    $this->artisan('payouts:backfill-recipient-fingerprints', ['--sleep' => 0])
        ->expectsOutputToContain('Filled 2; skipped 1')
        ->assertFailed();

    $expected = PayoutRecipientFingerprint::make('057', OIH_ACCOUNT_NUMBER);
    expect($old->fresh()->recipient_fingerprint)->toBe($expected)
        ->and($old->fresh()->updated_at->equalTo($updatedAt))->toBeTrue()
        ->and($counsellorAccount->fresh()->recipient_fingerprint)->toBe($expected)
        ->and($unreachable->fresh()->recipient_fingerprint)->toBeNull()
        ->and($done->fresh()->recipient_fingerprint)->toBe(str_repeat('a', 64));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'RCP_oih_done'));

    $this->artisan('payouts:backfill-recipient-fingerprints', ['--sleep' => 0, '--dry-run' => true])->expectsOutputToContain('CounsellorPayoutAccount: 1 to fill.')->assertSuccessful();
});

test('the backfill succeeds when everything is filled, and skips a row with no recipient code', function () {
    Http::fake(['*/transferrecipient/*' => Http::response(['status' => true, 'data' => ['details' => ['account_number' => OIH_ACCOUNT_NUMBER, 'bank_code' => '057']]], 200)]);
    [$organization] = oihOrganization();
    oihAccount($organization, ['recipient_code' => 'RCP_oih_ok', 'recipient_fingerprint' => null]);

    $this->artisan('payouts:backfill-recipient-fingerprints', ['--sleep' => 0])->assertSuccessful();

    [$other] = oihOrganization();
    $blank = oihAccount($other, ['recipient_code' => '', 'recipient_fingerprint' => null]);
    $this->artisan('payouts:backfill-recipient-fingerprints', ['--sleep' => 0])
        ->expectsOutputToContain('1 with no recipient code')
        ->assertFailed();
    expect($blank->fresh()->recipient_fingerprint)->toBeNull();
    Http::assertSentCount(1);
});

test('the backfill retries a throttled row, and stops when Paystack keeps throttling', function () {
    Http::fakeSequence('*/transferrecipient/RCP_oih_throttled')
        ->push(['status' => false], 429)
        ->push(['status' => true, 'data' => ['details' => ['account_number' => OIH_ACCOUNT_NUMBER, 'bank_code' => '057']]], 200);
    [$organization] = oihOrganization();
    $throttled = oihAccount($organization, ['recipient_code' => 'RCP_oih_throttled', 'recipient_fingerprint' => null]);

    $this->artisan('payouts:backfill-recipient-fingerprints', ['--sleep' => 0, '--backoff' => 0])->assertSuccessful();
    expect($throttled->fresh()->recipient_fingerprint)->toBe(PayoutRecipientFingerprint::make('057', OIH_ACCOUNT_NUMBER));

    Http::fake(['*/transferrecipient/*' => Http::response(['status' => false], 429)]);
    foreach (range(1, 5) as $i) {
        oihCounsellorAccount(['recipient_code' => "RCP_oih_429_{$i}"]);
    }

    $this->artisan('payouts:backfill-recipient-fingerprints', ['--sleep' => 0, '--backoff' => 0, '--retries' => 1])
        ->expectsOutputToContain('stopping')
        ->assertFailed();
    // Three rows in a row stayed throttled (2 calls each), then it stopped.
    Http::assertSentCount(6);
});

// ---- Review follow-ups (security M1/M2/M3, code review) ----

test('removing an admin sends an approved account back for review, and approval is refused until it is submitted again', function () {
    [$organization, $owner, $admin] = oihOrganization();
    $account = oihAccount($organization);
    OrganizationPayoutAccountEvent::query()->forceCreate(['organization_id' => $organization->id, 'action' => 'created', 'created_at' => now()->subDays(10)]);
    $platformAdmin = oihPlatformAdmin();

    $this->actingAs($owner)->deleteJson(route('organizations.admins.destroy', ['organizationId' => $organization->id, 'userId' => $admin->id]))->assertSuccessful();

    $account->refresh();
    expect($account->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value)
        ->and($account->revision)->toBe(3)
        ->and(GetOrganizationPayoutHoldAction::new()->execute($organization->fresh(), $account))->toBe(GetOrganizationPayoutHoldAction::ACCOUNT_NOT_APPROVED)
        ->and(OrganizationPayoutAccountEvent::query()->where('action', 'roster_changed')->sole())
        ->actor_id->toBe($owner->id)
        ->revision->toBe(3);
    Notification::assertSentTo($platformAdmin, OrganizationPayoutAccountAwaitingReviewNotification::class, fn ($n) => $n->toArray($platformAdmin)['sentBackBecause'] === 'roster_changed');

    $review = fn () => $this->actingAs($platformAdmin)->post(route('admin.organization_payout_accounts.review', ['accountId' => $account->id]), ['decision' => 'approve', 'revision' => 3]);
    $review()->assertSessionHasErrors(['alert']);
    expect(session('errors')->first('alert'))->toContain("can't be approved until");

    // After the 72 hours it is still refused: the removal came after the details were submitted.
    $this->travel(73)->hours();
    $review()->assertSessionHasErrors(['alert' => ReviewOrganizationPayoutAccountAction::ROSTER_CHANGED_SINCE_SUBMISSION]);
    expect($account->fresh()->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value);
    expect(collect(oihReviewRows($this, $platformAdmin))->firstWhere('id', $account->id))
        ->rosterBlocksApproval->toBeTrue()
        ->canApprove->toBeFalse();

    // Rejecting is still possible.
    $this->actingAs($platformAdmin)->post(route('admin.organization_payout_accounts.review', ['accountId' => $account->id]), ['decision' => 'reject', 'reason' => 'Roster changed', 'revision' => 3])->assertSessionHasNoErrors();
});

test('demoting an owner sends the account back too; promoting an admin does not', function () {
    [$organization, $owner, $admin] = oihOrganization();
    $account = oihAccount($organization);
    $base = route('organizations.admins.update', ['organizationId' => $organization->id, 'userId' => $admin->id]);

    $this->actingAs($owner)->patchJson($base, ['role' => 'OWNER'])->assertSuccessful();
    expect($account->fresh()->only('status', 'revision'))->toBe(['status' => 'APPROVED', 'revision' => 2]);

    $this->actingAs($owner)->patchJson($base, ['role' => 'ADMIN'])->assertSuccessful();
    expect($account->fresh()->only('status', 'revision'))->toBe(['status' => 'PENDING_REVIEW', 'revision' => 3]);
});

test('a removal tells the person removed, everyone still running it and the contact emails, with when changes unfreeze', function () {
    [$organization, $owner, $admin] = oihOrganization();
    $second = oihUser();
    $organization->admins()->attach($second->id, ['role' => OrganizationAdminRoleEnum::admin->value]);

    $this->actingAs($owner)->deleteJson(route('organizations.admins.destroy', ['organizationId' => $organization->id, 'userId' => $admin->id]))->assertSuccessful();

    $until = now()->addHours(72)->utc()->format('j M Y, H:i').' UTC';
    Notification::assertSentTo([$owner, $second, $admin], OrganizationRosterChangedNotification::class, fn ($n, $channels) => $channels === ['database', 'mail']);
    Notification::assertSentTo($admin, OrganizationRosterChangedNotification::class, function ($n) use ($admin, $until) {
        $entry = OrganizationRosterChangedNotification::present($n->toArray($admin));

        return str_contains($entry->message, 'You were removed as an admin') && str_contains($entry->message, $until) && $entry->url === null;
    });
    Notification::assertSentTo($owner, OrganizationRosterChangedNotification::class, function ($n) use ($owner, $admin) {
        $mail = json_encode($n->toMail($owner)->toArray());

        return str_contains($mail, 'An admin of') && str_contains($mail, 'contact TalkTherapy support') && ! str_contains($mail, $admin->name);
    });
    Notification::assertSentOnDemand(OrganizationRosterChangedNotification::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'oih.clinic@example.com');
});

test('an owner or admin deleting their account counts as a removal', function () {
    [$organization, $owner, $admin] = oihOrganization();
    $account = oihAccount($organization);
    $admin->forceFill(['password' => bcrypt('secret-pass')])->save();

    $this->actingAs($admin)->delete(route('profile.destroy'), ['password' => 'secret-pass'])->assertSessionHasNoErrors();

    expect($admin->fresh()->trashed())->toBeTrue()
        ->and(OrganizationAdminEvent::query()->sole()->only('action', 'user_id', 'from_role'))->toBe(['action' => 'removed', 'user_id' => $admin->id, 'from_role' => 'ADMIN'])
        ->and($account->fresh()->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value);
    Notification::assertSentTo($owner, OrganizationRosterChangedNotification::class);
    Notification::assertNotSentTo($admin, OrganizationRosterChangedNotification::class);
});

test('a roster event can never be backdated by the app (created_at is not mass-assignable)', function () {
    [$organization, $owner, $admin] = oihOrganization();

    $event = OrganizationAdminEvent::query()->create(['organization_id' => $organization->id, 'action' => 'removed', 'user_id' => $admin->id, 'actor_id' => $owner->id, 'from_role' => 'ADMIN', 'created_at' => now()->subDays(10)]);

    expect($event->fresh()->created_at->gt(now()->subMinute()))->toBeTrue()
        ->and(OrganizationAdminEvent::payoutAccountChangeBlockedUntil($organization->id))->not->toBeNull();
});

test('an admin changing the contact email is recorded and told to the previous address and every owner; later notices reach both', function () {
    [$organization, $owner, $admin] = oihOrganization();
    $second = oihUser();
    $organization->admins()->attach($second->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

    oihUpdate($this, $admin, $organization, ['email' => 'takeover@example.com'])->assertSessionHasNoErrors();

    expect(OrganizationContactEmailEvent::query()->sole()->only('actor_id', 'from_email', 'to_email'))
        ->toBe(['actor_id' => $admin->id, 'from_email' => 'oih.clinic@example.com', 'to_email' => 'takeover@example.com'])
        ->and(fn () => OrganizationContactEmailEvent::query()->first()->delete())->toThrow(LogicException::class);
    Notification::assertSentTo([$owner, $second], OrganizationContactEmailChangedNotification::class);
    Notification::assertNotSentTo($admin, OrganizationContactEmailChangedNotification::class);
    Notification::assertSentOnDemand(OrganizationContactEmailChangedNotification::class, fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === 'oih.clinic@example.com');
    expect($organization->fresh()->recentContactEmails())->toBe(['takeover@example.com', 'oih.clinic@example.com']);

    // A later security notice goes to both addresses -- but never twice to someone told by account.
    $owner->forceFill(['email' => 'TAKEOVER@example.com'])->save();
    oihUpdate($this, $owner, $organization, ['legalName' => 'Oih Renamed Ltd'])->assertSessionHasNoErrors();
    $addresses = collect(Notification::sentNotifications()[AnonymousNotifiable::class] ?? [])->flatten(2)
        ->filter(fn ($sent) => $sent['notification'] instanceof OrganizationIdentityChangedNotification)
        ->pluck('notifiable.routes.mail')->all();
    expect($addresses)->toBe(['oih.clinic@example.com']);

    // After 30 days the old address is forgotten.
    $this->travel(31)->days();
    expect($organization->fresh()->recentContactEmails())->toBe(['takeover@example.com']);
});

test('an owner saving unchanged identity fields, or only the description, changes nothing about the account', function () {
    [$organization, $owner] = oihOrganization();
    $account = oihAccount($organization);

    oihUpdate($this, $owner, $organization, ['legalName' => 'Oih Clinic Ltd', 'registrationNumber' => $organization->registration_number, 'email' => 'oih.clinic@example.com'])->assertSessionHasNoErrors();
    oihUpdate($this, $owner, $organization, ['description' => 'Only this'])->assertSessionHasNoErrors();

    expect($account->fresh()->only('status', 'revision'))->toBe(['status' => 'APPROVED', 'revision' => 2])
        ->and(OrganizationPayoutAccountEvent::query()->count())->toBe(0)
        ->and(OrganizationContactEmailEvent::query()->count())->toBe(0);
    Notification::assertNothingSent();

    // Only the email: the contact email notice, nothing about identity.
    oihUpdate($this, $owner, $organization, ['email' => 'new@example.com'])->assertSessionHasNoErrors();
    expect($account->fresh()->only('status', 'revision'))->toBe(['status' => 'APPROVED', 'revision' => 2]);
    Notification::assertSentTo($owner, OrganizationContactEmailChangedNotification::class);
    Notification::assertNotSentTo($owner, OrganizationIdentityChangedNotification::class);
    Notification::assertSentOnDemandTimes(OrganizationIdentityChangedNotification::class, 0);
});

test('a refused identity change stores no logo', function () {
    Storage::fake('public');
    [$organization, , $admin] = oihOrganization();

    $this->actingAs($admin)->post(route('organizations.update', ['organizationId' => $organization->id]), [
        '_method' => 'patch', 'legalName' => 'Not Allowed Ltd', 'logo' => UploadedFile::fake()->image('logo.jpg'),
    ])->assertSessionHasErrors('alert');

    expect(Storage::disk('public')->allFiles())->toBe([])
        ->and($organization->fresh()->logo)->toBeNull();
});

test('the dashboard says whether the viewer is an owner, and gives the lock end in UTC like the refusal', function () {
    [$organization, $owner, $admin] = oihOrganization();
    oihEvent($organization, 'removed', oihUser(), $owner, 'ADMIN', null, now()->subHour());

    $this->actingAs($owner)->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('viewerIsOwner', true)
            ->where('payoutAccount.changeBlockedUntilLabel', now()->addHours(71)->utc()->format('j M Y, H:i').' UTC'));
    $this->actingAs($admin)->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('viewerIsOwner', false));
});

test('registration hashes the account details Paystack registered, so it matches what the backfill reads back', function () {
    Http::fake([
        '*/bank/resolve*' => Http::response(['status' => true, 'data' => ['account_number' => OIH_ACCOUNT_NUMBER, 'account_name' => 'Oih Clinic Ltd']], 200),
        '*/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_oih_canon', 'details' => ['bank_name' => 'Oih Bank', 'bank_code' => '057', 'account_number' => OIH_ACCOUNT_NUMBER]]], 200),
    ]);
    [$organization, $owner] = oihOrganization();

    $this->actingAs($owner)->post(route('organizations.payout_account.store', ['organizationId' => $organization->id]), [
        'type' => 'NUBAN', 'accountNumber' => '553553553', 'bankCode' => '57', 'currency' => 'GHS',
    ])->assertSessionHasNoErrors();

    expect(OrganizationPayoutAccount::query()->sole()->recipient_fingerprint)->toBe(PayoutRecipientFingerprint::make('057', OIH_ACCOUNT_NUMBER))
        ->and(PayoutRecipientFingerprint::make('57', '553553553'))->not->toBe(PayoutRecipientFingerprint::make('057', OIH_ACCOUNT_NUMBER));
});

test('a counsellor payout account never serialises its recipient code or fingerprint', function () {
    expect(oihCounsellorAccount(['recipient_fingerprint' => str_repeat('b', 64)])->toArray())
        ->not->toHaveKey('recipient_code')
        ->not->toHaveKey('recipient_fingerprint');
});

// ---- Security re-check (N1/N2/N3) and the MySQL triggers ----

test('an unverified account claiming the contact address never silences the mail to it; a verified one gets it once', function () {
    oihFakePaystack('RCP_oih_n1');
    [$organization, $owner, $admin] = oihOrganization();
    $admin->forceFill(['email' => 'OIH.CLINIC@example.com', 'email_verified_at' => null])->save();

    oihSetAccount($this, $owner, $organization)->assertSessionHasNoErrors();

    Notification::assertSentTo($admin, OrganizationPayoutAccountChangedNotification::class, fn ($n, $channels) => $channels === ['database']);
    Notification::assertSentOnDemand(OrganizationPayoutAccountChangedNotification::class, fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === 'oih.clinic@example.com');

    // Verified: their own notice carries the mail, so the address isn't mailed twice.
    $admin->forceFill(['email_verified_at' => now()])->save();
    Notification::fake();
    oihSetAccount($this, $owner, $organization)->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(OrganizationPayoutAccountChangedNotification::class, 0);
});

test('an owner\'s unverified account using the previous contact address doesn\'t stop the change notice reaching it', function () {
    [$organization, $owner, $admin] = oihOrganization();
    $owner->forceFill(['email' => 'oih.clinic@example.com', 'email_verified_at' => null])->save();

    oihUpdate($this, $admin, $organization, ['email' => 'takeover@example.com'])->assertSessionHasNoErrors();

    Notification::assertSentOnDemand(OrganizationContactEmailChangedNotification::class, fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === 'oih.clinic@example.com');
});

test('a former contact address hears only that the payout account changed, without its details', function () {
    oihFakePaystack('RCP_oih_n3');
    [$organization, $owner, $admin] = oihOrganization();
    oihUpdate($this, $admin, $organization, ['email' => 'current@example.com'])->assertSessionHasNoErrors();
    Notification::fake();

    oihSetAccount($this, $owner, $organization)->assertSessionHasNoErrors();

    Notification::assertSentOnDemand(OrganizationPayoutAccountChangedNotification::class, fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === 'current@example.com');
    Notification::assertSentOnDemandTimes(OrganizationPayoutAccountChangedNotification::class, 1);
    Notification::assertSentOnDemand(OrganizationPayoutAccountChangedForFormerContactNotification::class, function ($n, $channels, $notifiable) {
        $mail = json_encode($n->toMail($notifiable)->toArray());

        return $notifiable->routes['mail'] === 'oih.clinic@example.com' && $channels === ['mail']
            && ! str_contains($mail, '****') && ! str_contains($mail, 'Oih Bank') && str_contains($mail, 'was added or changed');
    });
});

test('a super administrator deleting an owner or admin\'s account counts as a removal too', function () {
    [$organization, $owner, $admin] = oihOrganization();
    $account = oihAccount($organization);
    $superAdmin = oihPlatformAdmin();

    UserService::new()->deleteUserByAdmin(UpdateUserDTO::new()->fromArray(['user' => $superAdmin, 'updatedUser' => $admin]));

    expect($admin->fresh()->trashed())->toBeTrue()
        ->and(OrganizationAdminEvent::query()->sole()->only('action', 'user_id', 'actor_id', 'from_role'))
        ->toBe(['action' => 'removed', 'user_id' => $admin->id, 'actor_id' => $superAdmin->id, 'from_role' => 'ADMIN'])
        ->and($account->fresh()->only('status', 'revision'))->toBe(['status' => 'PENDING_REVIEW', 'revision' => 3]);
    Notification::assertSentTo($owner, OrganizationRosterChangedNotification::class);
    Notification::assertNotSentTo($admin, OrganizationRosterChangedNotification::class);
});

test('on MySQL the roster and contact email events refuse changes and are never dated in the past', function () {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('The created_at triggers are MySQL only.');
    }

    [$organization, $owner, $admin] = oihOrganization();
    $past = now()->subDays(10);
    $roster = oihEvent($organization, 'removed', $admin, $owner, 'ADMIN', null, $past);
    $contact = OrganizationContactEmailEvent::query()->forceCreate(['organization_id' => $organization->id, 'from_email' => 'a@example.com', 'to_email' => 'b@example.com', 'created_at' => $past]);

    foreach (['organization_admin_events' => $roster->id, 'organization_contact_email_events' => $contact->id] as $table => $id) {
        expect(fn () => DB::table($table)->where('id', $id)->update(['created_at' => $past]))->toThrow(QueryException::class)
            ->and(fn () => DB::table($table)->where('id', $id)->delete())->toThrow(QueryException::class)
            ->and(DB::table($table)->where('id', $id)->value('created_at'))->toBeGreaterThan($past->copy()->addDays(9)->format('Y-m-d H:i:s'));
    }
    expect(OrganizationAdminEvent::payoutAccountChangeBlockedUntil($organization->id))->not->toBeNull();
})->group('mysql-triggers');

// ---- Seed ----

test('the demo seeder makes a pending account after a removal and one shared with a counsellor', function () {
    $this->seed(OrganizationIdentityHardeningDemoSeeder::class);

    $roster = Organization::query()->where('name', 'Identity Demo Organisation -- Roster')->sole();
    $shared = Organization::query()->where('name', 'Identity Demo Organisation -- Shared')->sole();
    expect(OrganizationAdminEvent::payoutAccountChangeBlockedUntil($roster->id))->not->toBeNull();

    $rows = collect(oihReviewRows($this, oihPlatformAdmin()))->keyBy(fn ($row) => $row['organization']['name']);
    expect($rows['Identity Demo Organisation -- Roster']['rosterChanges'])->not->toBeEmpty()
        ->and($rows['Identity Demo Organisation -- Shared']['sharedWith'])->toBe(['organizations' => 0, 'counsellors' => 1])
        ->and($shared->payoutAccount->status)->toBe('PENDING_REVIEW');
});

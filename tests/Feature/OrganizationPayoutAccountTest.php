<?php

use App\Actions\Organization\PayoutAccount\SetOrganizationPayoutAccountAction;
use App\Actions\Payout\RegisterPaystackTransferRecipientAction;
use App\Enums\AdministratorTypeEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use App\Models\Request;
use App\Models\User;
use App\Notifications\OrganizationPayoutAccountAwaitingReviewNotification;
use App\Notifications\OrganizationPayoutAccountChangedNotification;
use Database\Seeders\OrganizationPayoutAccountDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

// SCRUM-544 (P8-4): an organisation's payout account -- added or changed by an owner only (Paystack resolves it), approved
// or rejected by a platform administrator, every event recorded and told to the owners and admins, and payouts waiting
// after approval. Helpers are file-local and opa-prefixed (--parallel).

const OPA_ACCOUNT_NUMBER = '0123456789';
const OPA_TIN = 'C0099887766';

function opaFakePaystack(string $accountName = 'Opa Clinic Ltd', string $recipientCode = 'RCP_opa_1'): void
{
    Http::fake([
        '*/bank/resolve*' => Http::response(['status' => true, 'data' => ['account_number' => OPA_ACCOUNT_NUMBER, 'account_name' => $accountName]], 200),
        '*/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => $recipientCode, 'details' => ['bank_name' => 'Opa Bank']]], 200),
    ]);
}

function opaUser(): User
{
    return User::factory()->adult()->create(['email_verified_at' => now()]);
}

function opaPlatformAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(['email_verified_at' => now()]);
}

// A verified provider with an owner and a (non-owner) admin.
function opaOrganization(array $attributes = []): array
{
    $organization = Organization::factory()->create(['legal_name' => 'Opa Clinic Ltd', 'is_provider' => true, 'verified_at' => now()->subMonth(), ...$attributes]);
    $owner = opaUser();
    $admin = opaUser();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);

    return [$organization, $owner, $admin];
}

function opaPayload(array $overrides = []): array
{
    return ['type' => 'NUBAN', 'accountNumber' => OPA_ACCOUNT_NUMBER, 'bankCode' => '057', 'currency' => 'GHS', 'taxIdentificationNumber' => OPA_TIN, ...$overrides];
}

function opaSubmit($test, User $user, Organization $organization, array $overrides = [])
{
    return $test->actingAs($user)->post(route('organizations.payout_account.store', ['organizationId' => $organization->id]), opaPayload($overrides));
}

function opaReview($test, User $admin, OrganizationPayoutAccount $account, string $decision, ?string $reason = null, ?int $revision = null)
{
    return $test->actingAs($admin)->post(route('admin.organization_payout_accounts.review', ['accountId' => $account->id]), [
        'decision' => $decision, 'reason' => $reason, 'revision' => $revision ?? $account->revision,
    ]);
}

beforeEach(function () {
    config(['payments.organization_revenue_share.enabled' => true, 'payments.organization_payout_account.usable_after_hours' => 72]);
    Notification::fake();
});

test('an owner adds an account: Paystack resolves it, the name is stored, it waits for review and everyone is told', function () {
    opaFakePaystack();
    [$organization, $owner, $admin] = opaOrganization();
    $platformAdmin = opaPlatformAdmin();

    opaSubmit($this, $owner, $organization)->assertSessionHasNoErrors();

    $account = OrganizationPayoutAccount::query()->sole();
    expect($account->organization_id)->toBe($organization->id)
        ->and($account->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value)
        ->and($account->account_name)->toBe('Opa Clinic Ltd')
        ->and($account->bank_name)->toBe('Opa Bank')
        ->and($account->masked_account_number)->toBe('**** 6789')
        ->and($account->recipient_code)->toBe('RCP_opa_1')
        ->and($account->revision)->toBe(1)
        ->and($account->created_by_id)->toBe($owner->id)
        ->and($account->usable_from)->toBeNull()
        ->and($account->isUsableForPayouts())->toBeFalse();

    expect(OrganizationPayoutAccountEvent::query()->sole())
        ->action->toBe(OrganizationPayoutAccountEvent::CREATED)
        ->actor_id->toBe($owner->id)
        ->revision->toBe(1)
        ->masked_account_number->toBe('**** 6789')
        ->account_name->toBe('Opa Clinic Ltd')
        ->legal_name->toBe('Opa Clinic Ltd');

    Notification::assertSentTo([$owner, $admin], OrganizationPayoutAccountChangedNotification::class, fn ($notification, $channels) => $channels === ['database', 'mail']);
    Notification::assertSentTo($platformAdmin, OrganizationPayoutAccountAwaitingReviewNotification::class);
    // The organisation's own contact email is emailed too (mail only).
    Notification::assertSentOnDemand(OrganizationPayoutAccountChangedNotification::class, function ($notification, $channels, $notifiable) use ($organization) {
        $mail = json_encode($notification->toMail($notifiable)->toArray());

        return $notifiable->routes['mail'] === $organization->email && $channels === ['mail']
            && str_contains($mail, '**** 6789') && ! str_contains($mail, OPA_ACCOUNT_NUMBER) && ! str_contains($mail, OPA_TIN);
    });
    Http::assertSent(fn ($request) => str_contains($request->url(), '/bank/resolve'));
});

test('without a contact email only the owners and admins are told; a decision never emails the contact address', function () {
    opaFakePaystack();
    [$organization, $owner] = opaOrganization(['email' => null]);

    opaSubmit($this, $owner, $organization)->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(OrganizationPayoutAccountChangedNotification::class, 0);

    $organization->forceFill(['email' => 'clinic@example.com'])->save();
    opaReview($this, opaPlatformAdmin(), OrganizationPayoutAccount::query()->sole(), 'approve')->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(OrganizationPayoutAccountChangedNotification::class, 0);
});

test('an organisation can submit its account at most 5 times an hour', function () {
    opaFakePaystack();
    [$organization, $owner] = opaOrganization();

    foreach (range(1, 5) as $ignored) {
        opaSubmit($this, $owner, $organization)->assertSessionHasNoErrors();
    }
    opaSubmit($this, $owner, $organization)->assertSessionHasErrors(['alert' => SetOrganizationPayoutAccountAction::TOO_MANY]);

    Http::assertSentCount(10); // 5 resolves + 5 recipients, none for the sixth
    expect(OrganizationPayoutAccount::query()->sole()->revision)->toBe(5);

    $this->travel(61)->minutes();
    opaSubmit($this, $owner, $organization)->assertSessionHasNoErrors();
});

test('re-submitting while it still waits for review tells the organisation again, not the platform admins', function () {
    opaFakePaystack();
    [$organization, $owner, $admin] = opaOrganization();
    $platformAdmin = opaPlatformAdmin();

    opaSubmit($this, $owner, $organization)->assertSessionHasNoErrors();
    opaSubmit($this, $owner, $organization)->assertSessionHasNoErrors();

    Notification::assertSentToTimes($platformAdmin, OrganizationPayoutAccountAwaitingReviewNotification::class, 1);
    Notification::assertSentToTimes($admin, OrganizationPayoutAccountChangedNotification::class, 2);

    // After a decision, a change is news to them again.
    opaReview($this, $platformAdmin, OrganizationPayoutAccount::query()->sole(), 'reject', 'Wrong account');
    opaSubmit($this, $owner, $organization)->assertSessionHasNoErrors();
    Notification::assertSentToTimes($platformAdmin, OrganizationPayoutAccountAwaitingReviewNotification::class, 2);
    Notification::assertSentToTimes($owner, OrganizationPayoutAccountChangedNotification::class, 4);
});

test('a person resolves at most the daily number of accounts, counsellor destinations and organisation accounts together', function () {
    config(['payments.account_resolves_per_day' => 2]);
    opaFakePaystack();
    [$organization, $owner] = opaOrganization();
    Counsellor::factory()->create(['user_id' => $owner->id, 'verified_at' => now(), 'verification_expires_at' => now()->addYear()]);
    $destination = ['type' => 'NUBAN', 'accountNumber' => OPA_ACCOUNT_NUMBER, 'bankCode' => '057', 'currency' => 'GHS'];

    $this->actingAs($owner)->post(route('payout.destination.store'), $destination)->assertSessionHasNoErrors();
    opaSubmit($this, $owner, $organization)->assertSessionHasNoErrors();

    opaSubmit($this, $owner, $organization)->assertSessionHasErrors(['alert' => RegisterPaystackTransferRecipientAction::TOO_MANY]);
    $this->actingAs($owner)->post(route('payout.destination.store'), $destination)->assertSessionHasErrors(['alert' => RegisterPaystackTransferRecipientAction::TOO_MANY]);
    Http::assertSentCount(4);

    // Someone else isn't affected, and the next day it starts again.
    [$other, $otherOwner] = opaOrganization();
    opaSubmit($this, $otherOwner, $other)->assertSessionHasNoErrors();
    $this->travel(86401)->seconds();
    opaSubmit($this, $owner, $organization)->assertSessionHasNoErrors();
});

test('a failed submission never flashes the account number or tax number back', function () {
    [$organization, $owner] = opaOrganization();

    opaSubmit($this, $owner, $organization, ['type' => 'NOPE'])->assertSessionHasErrors('type');

    expect(session()->getOldInput())->not->toHaveKey('accountNumber')->not->toHaveKey('taxIdentificationNumber')
        ->and(session()->getOldInput('bankCode'))->toBe('057');
});

test('the full account number is never stored, and never in a notification', function () {
    opaFakePaystack();
    [$organization, $owner, $admin] = opaOrganization();
    $platformAdmin = opaPlatformAdmin();

    opaSubmit($this, $owner, $organization);

    $row = (array) DB::table('organization_payout_accounts')->first();
    $events = DB::table('organization_payout_account_events')->get()->toJson();
    expect(json_encode($row))->not->toContain(OPA_ACCOUNT_NUMBER)->and($events)->not->toContain(OPA_ACCOUNT_NUMBER);

    $checked = 0;
    Notification::assertSentTo($owner, OrganizationPayoutAccountChangedNotification::class, function ($notification) use ($owner, &$checked) {
        $text = json_encode($notification->toArray($owner)).json_encode($notification->toMail($owner)->toArray())
            .json_encode(OrganizationPayoutAccountChangedNotification::present($notification->toArray($owner)));
        expect($text)->not->toContain(OPA_ACCOUNT_NUMBER)->not->toContain(OPA_TIN)->toContain('**** 6789');
        $checked++;

        return true;
    });
    Notification::assertSentTo($platformAdmin, OrganizationPayoutAccountAwaitingReviewNotification::class, function ($notification) use ($platformAdmin, &$checked) {
        $text = json_encode($notification->toArray($platformAdmin)).json_encode($notification->toMail($platformAdmin)->toArray());
        expect($text)->not->toContain(OPA_ACCOUNT_NUMBER)->not->toContain(OPA_TIN);
        $checked++;

        return true;
    });
    expect($checked)->toBe(2);
});

test('only an owner can add or change it -- not an admin, a member, an outsider or a platform admin', function (string $who) {
    opaFakePaystack();
    [$organization, , $admin] = opaOrganization();
    $user = match ($who) {
        'admin' => $admin,
        'member' => tap(opaUser(), fn (User $member) => OrganizationMember::query()->create(['organization_id' => $organization->id, 'user_id' => $member->id, 'status' => OrganizationMemberStatusEnum::active->value, 'source' => 'INVITED'])),
        'outsider' => opaUser(),
        'platform admin' => opaPlatformAdmin(),
    };

    opaSubmit($this, $user, $organization)->assertSessionHasErrors('alert');

    expect(OrganizationPayoutAccount::query()->count())->toBe(0)
        ->and(OrganizationPayoutAccountEvent::query()->count())->toBe(0);
    Http::assertNothingSent();
    Notification::assertNothingSent();
})->with(['admin', 'member', 'outsider', 'platform admin']);

test('an unverified, non-provider or deleted organisation can\'t have one', function (string $state) {
    opaFakePaystack();
    [$organization, $owner] = opaOrganization(match ($state) {
        'unverified' => ['verified_at' => null],
        'not a provider' => ['is_provider' => false, 'is_consumer' => true],
        default => [],
    });
    if ($state === 'deleted') {
        $organization->delete();
    }

    opaSubmit($this, $owner, $organization)->assertSessionHasErrors('alert');

    expect(OrganizationPayoutAccount::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with(['unverified', 'not a provider', 'deleted']);

test('a Paystack refusal stores nothing and tells nobody', function () {
    Http::fake(['*/bank/resolve*' => Http::response(['status' => false, 'message' => 'Could not resolve'], 422)]);
    [$organization, $owner] = opaOrganization();

    opaSubmit($this, $owner, $organization)->assertSessionHasErrors('alert');

    expect(OrganizationPayoutAccount::query()->count())->toBe(0);
    Notification::assertNothingSent();
});

test('with the revenue share switched off, every route is a 404 and the dashboard has no section', function () {
    config(['payments.organization_revenue_share.enabled' => false]);
    opaFakePaystack();
    [$organization, $owner] = opaOrganization();
    $account = OrganizationPayoutAccount::factory()->create(['organization_id' => $organization->id]);

    opaSubmit($this, $owner, $organization)->assertNotFound();
    opaReview($this, opaPlatformAdmin(), $account, 'approve')->assertNotFound();

    $this->actingAs($owner)->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertInertia(fn ($page) => $page->where('payoutAccount', null));
    $this->actingAs(opaPlatformAdmin())->get(route('administrator.payouts', ['tab' => 'accounts']))
        ->assertInertia(fn ($page) => $page->where('organizationPayoutAccounts', null));
    expect($account->fresh()->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value);
});

test('a change goes back to review: the approval is cleared, the revision goes up, and everyone is told again', function () {
    opaFakePaystack('Opa Clinic Ltd', 'RCP_opa_2');
    [$organization, $owner, $admin] = opaOrganization();
    $account = OrganizationPayoutAccount::factory()->approved(now()->subWeek())->create(['organization_id' => $organization->id, 'reviewed_by_id' => opaPlatformAdmin()->id]);
    expect($account->isUsableForPayouts())->toBeTrue();

    opaSubmit($this, $owner, $organization, ['taxIdentificationNumber' => null])->assertSessionHasNoErrors();

    $account->refresh();
    expect($account->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value)
        ->and($account->revision)->toBe(2)
        ->and($account->recipient_code)->toBe('RCP_opa_2')
        ->and($account->reviewed_by_id)->toBeNull()
        ->and($account->reviewed_at)->toBeNull()
        ->and($account->usable_from)->toBeNull()
        ->and($account->tax_identification_number)->toBeNull()
        ->and($account->isUsableForPayouts())->toBeFalse()
        ->and(OrganizationPayoutAccount::query()->count())->toBe(1)
        ->and(OrganizationPayoutAccountEvent::query()->sole()->action)->toBe(OrganizationPayoutAccountEvent::CHANGED)
        ->and(OrganizationPayoutAccountEvent::query()->sole()->revision)->toBe(2);

    Notification::assertSentTo([$owner, $admin], OrganizationPayoutAccountChangedNotification::class, fn ($notification) => $notification->toArray($owner)['event'] === 'changed');
});

test('a platform admin approves it; payouts wait the configured hours after approval, never less than 24', function (int $configured, int $hours) {
    config(['payments.organization_payout_account.usable_after_hours' => $configured]);
    [$organization, $owner, $admin] = opaOrganization();
    $account = OrganizationPayoutAccount::factory()->create(['organization_id' => $organization->id, 'created_by_id' => $owner->id]);
    $platformAdmin = opaPlatformAdmin();
    $this->freezeSecond();

    opaReview($this, $platformAdmin, $account, 'approve')->assertSessionHasNoErrors();

    $account->refresh();
    expect($account->status)->toBe(OrganizationPayoutAccountStatusEnum::approved->value)
        ->and($account->reviewed_by_id)->toBe($platformAdmin->id)
        ->and($account->reviewed_at->equalTo(now()))->toBeTrue()
        ->and($account->usable_from->equalTo(now()->addHours($hours)))->toBeTrue()
        ->and($account->isUsableForPayouts())->toBeFalse();

    $this->travelTo(now()->addHours($hours)->subSecond());
    expect($account->fresh()->isUsableForPayouts())->toBeFalse();
    $this->travel(1)->seconds();
    expect($account->fresh()->isUsableForPayouts())->toBeTrue();

    expect(OrganizationPayoutAccountEvent::query()->sole())->action->toBe(OrganizationPayoutAccountEvent::APPROVED)->actor_id->toBe($platformAdmin->id)
        ->legal_name->toBe('Opa Clinic Ltd')->revision->toBe(1);
    Notification::assertSentTo([$owner, $admin], OrganizationPayoutAccountChangedNotification::class, fn ($notification) => $notification->toArray($owner)['event'] === 'approved'
        && $notification->toArray($owner)['usableFrom'] !== null);
})->with(['72 hours' => [72, 72], '24 hours' => [24, 24], 'values below 24 are raised to 24' => [0, 24], '5 is raised too' => [5, 24]]);

test('the env value is raised to 24 hours too', function () {
    $_ENV['PAYMENTS_ORGANIZATION_PAYOUT_ACCOUNT_WAIT_HOURS'] = $_SERVER['PAYMENTS_ORGANIZATION_PAYOUT_ACCOUNT_WAIT_HOURS'] = '1';
    putenv('PAYMENTS_ORGANIZATION_PAYOUT_ACCOUNT_WAIT_HOURS=1');

    try {
        expect((require config_path('payments.php'))['organization_payout_account']['usable_after_hours'])->toBe(24);
    } finally {
        unset($_ENV['PAYMENTS_ORGANIZATION_PAYOUT_ACCOUNT_WAIT_HOURS'], $_SERVER['PAYMENTS_ORGANIZATION_PAYOUT_ACCOUNT_WAIT_HOURS']);
        putenv('PAYMENTS_ORGANIZATION_PAYOUT_ACCOUNT_WAIT_HOURS');
    }
});

test('rejecting needs a reason, which is stored, recorded and told to the organisation', function () {
    [$organization, $owner, $admin] = opaOrganization();
    $account = OrganizationPayoutAccount::factory()->create(['organization_id' => $organization->id]);
    $platformAdmin = opaPlatformAdmin();

    opaReview($this, $platformAdmin, $account, 'reject')->assertSessionHasErrors('reason');
    opaReview($this, $platformAdmin, $account, 'reject', '   ')->assertSessionHasErrors();
    expect($account->fresh()->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value);
    Notification::assertNothingSent();

    opaReview($this, $platformAdmin, $account, 'reject', 'Name does not match the legal name.')->assertSessionHasNoErrors();

    $account->refresh();
    expect($account->status)->toBe(OrganizationPayoutAccountStatusEnum::rejected->value)
        ->and($account->rejection_reason)->toBe('Name does not match the legal name.')
        ->and($account->usable_from)->toBeNull();
    expect(OrganizationPayoutAccountEvent::query()->sole())->action->toBe('rejected')->reason->toBe('Name does not match the legal name.');
    Notification::assertSentTo([$owner, $admin], OrganizationPayoutAccountChangedNotification::class, function ($notification) use ($owner) {
        return $notification->toArray($owner)['reason'] === 'Name does not match the legal name.'
            && str_contains(OrganizationPayoutAccountChangedNotification::present($notification->toArray($owner))->message, 'Name does not match');
    });
});

test('only a platform admin reviews -- not an owner or org admin, nor a platform admin who helps run it', function () {
    [$organization, $owner, $admin] = opaOrganization();
    $account = OrganizationPayoutAccount::factory()->create(['organization_id' => $organization->id, 'created_by_id' => $owner->id]);

    opaReview($this, $owner, $account, 'approve')->assertRedirect(route('home'));
    opaReview($this, $admin, $account, 'approve')->assertRedirect(route('home'));

    $insider = opaPlatformAdmin();
    $organization->admins()->attach($insider->id, ['role' => OrganizationAdminRoleEnum::admin->value]);
    opaReview($this, $insider, $account, 'approve')->assertSessionHasErrors('alert');

    expect($account->fresh()->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value)
        ->and(OrganizationPayoutAccountEvent::query()->count())->toBe(0);
});

test('a decision lands only on the revision shown, and only once', function () {
    [$organization, $owner] = opaOrganization();
    $account = OrganizationPayoutAccount::factory()->create(['organization_id' => $organization->id, 'created_by_id' => $owner->id, 'revision' => 3]);
    $platformAdmin = opaPlatformAdmin();

    opaReview($this, $platformAdmin, $account, 'approve', null, 2)->assertSessionHasErrors('alert');
    expect($account->fresh()->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value);

    opaReview($this, $platformAdmin, $account, 'approve')->assertSessionHasNoErrors();
    opaReview($this, opaPlatformAdmin(), $account, 'reject', 'Too late')->assertSessionHasErrors('alert');

    expect($account->fresh()->status)->toBe(OrganizationPayoutAccountStatusEnum::approved->value)
        ->and(OrganizationPayoutAccountEvent::query()->count())->toBe(1);
});

test('an organisation that stopped being a verified provider can be rejected, not approved', function () {
    [$organization] = opaOrganization();
    $account = OrganizationPayoutAccount::factory()->create(['organization_id' => $organization->id]);
    $organization->forceFill(['verified_at' => null])->save();
    $platformAdmin = opaPlatformAdmin();

    opaReview($this, $platformAdmin, $account, 'approve')->assertSessionHasErrors('alert');
    opaReview($this, $platformAdmin, $account, 'reject', 'Not verified any more')->assertSessionHasNoErrors();

    expect($account->fresh()->status)->toBe(OrganizationPayoutAccountStatusEnum::rejected->value);
});

test('the tax number is encrypted at rest and shown to owners and platform admins only', function () {
    opaFakePaystack();
    [$organization, $owner, $admin] = opaOrganization();
    opaSubmit($this, $owner, $organization)->assertSessionHasNoErrors();

    $raw = DB::table('organization_payout_accounts')->value('tax_identification_number');
    expect($raw)->not->toBe(OPA_TIN)->not->toContain(OPA_TIN)
        ->and(Crypt::decryptString($raw))->toBe(OPA_TIN)
        ->and(OrganizationPayoutAccount::query()->sole()->toArray())->not->toHaveKey('tax_identification_number');

    $dashboard = fn (User $user) => $this->actingAs($user)->get(route('organizations.dashboard', ['organizationId' => $organization->id]));

    $dashboard($owner)->assertInertia(fn ($page) => $page
        ->where('payoutAccount.account.taxIdentificationNumber', OPA_TIN)
        ->where('payoutAccount.account.maskedAccountNumber', '**** 6789')
        ->where('payoutAccount.isOwner', true)
        ->where('payoutAccount.canEdit', true));
    $adminPage = $dashboard($admin)->assertInertia(fn ($page) => $page
        ->missing('payoutAccount.account.taxIdentificationNumber')
        ->where('payoutAccount.account.accountName', 'Opa Clinic Ltd')
        ->where('payoutAccount.isOwner', false)
        ->where('payoutAccount.canEdit', false));
    expect($adminPage->getContent())->not->toContain(OPA_TIN)->not->toContain(OPA_ACCOUNT_NUMBER);

    // Platform admins see the last 4 only.
    $adminList = $this->actingAs(opaPlatformAdmin())->get(route('administrator.payouts', ['tab' => 'accounts']))->assertInertia(fn ($page) => $page
        ->has('organizationPayoutAccounts.data', 1)
        ->where('organizationPayoutAccounts.data.0.maskedTaxIdentificationNumber', '**** 7766')
        ->missing('organizationPayoutAccounts.data.0.taxIdentificationNumber')
        ->where('organizationPayoutAccounts.data.0.accountName', 'Opa Clinic Ltd')
        ->where('organizationPayoutAccounts.data.0.organization.legalName', 'Opa Clinic Ltd'));
    expect($adminList->getContent())->not->toContain(OPA_TIN)->not->toContain(OPA_ACCOUNT_NUMBER);
});

test('the admin list holds only accounts waiting for review', function () {
    [$pending] = opaOrganization();
    [$approved] = opaOrganization();
    [$rejected] = opaOrganization();
    OrganizationPayoutAccount::factory()->create(['organization_id' => $pending->id]);
    OrganizationPayoutAccount::factory()->approved()->create(['organization_id' => $approved->id]);
    OrganizationPayoutAccount::factory()->create(['organization_id' => $rejected->id, 'status' => OrganizationPayoutAccountStatusEnum::rejected->value]);

    $this->actingAs(opaPlatformAdmin())->get(route('administrator.payouts', ['tab' => 'accounts']))->assertInertia(fn ($page) => $page
        ->has('organizationPayoutAccounts.data', 1)
        ->where('organizationPayoutAccounts.meta.total', 1)
        ->where('organizationPayoutAccounts.data.0.organization.id', $pending->id));
});

// SCRUM-554: no cap -- 20 a page, oldest first, on its own page parameter (accounts_page).
test('the admin list pages every account waiting, oldest first, 20 at a time', function () {
    $accounts = OrganizationPayoutAccount::factory()->count(21)->create();
    $oldest = $accounts->first();
    $oldest->forceFill(['updated_at' => now()->subWeek()])->saveQuietly();

    $this->actingAs(opaPlatformAdmin())->get(route('administrator.payouts', ['tab' => 'accounts']))->assertInertia(fn ($page) => $page
        ->has('organizationPayoutAccounts.data', 20)
        ->where('organizationPayoutAccounts.data.0.id', $oldest->id)
        ->where('organizationPayoutAccounts.meta.total', 21)
        ->where('organizationPayoutAccounts.meta.last_page', 2));
    $this->actingAs(opaPlatformAdmin())->get(route('administrator.payouts', ['tab' => 'accounts', 'accounts_page' => 2]))->assertInertia(fn ($page) => $page
        ->has('organizationPayoutAccounts.data', 1)
        ->where('organizationPayoutAccounts.meta.current_page', 2));
});

test('the admin row compares with the legal name as verified, and flags a legal name changed since', function () {
    [$organization, $owner] = opaOrganization();
    $verification = new Request(['type' => RequestTypeEnum::organization->value, 'status' => RequestStatusEnum::accepted->value, 'data' => ['legalName' => 'Opa Clinic Ltd', 'registrationNumber' => 'X']]);
    $verification->from()->associate($organization);
    $verification->for()->associate($organization);
    $verification->save();
    OrganizationPayoutAccount::factory()->create(['organization_id' => $organization->id, 'created_by_id' => $owner->id, 'account_name' => 'Somebody Else']);
    $organization->forceFill(['legal_name' => 'Somebody Else'])->save();

    $this->actingAs(opaPlatformAdmin())->get(route('administrator.payouts', ['tab' => 'accounts']))->assertInertia(fn ($page) => $page
        ->where('organizationPayoutAccounts.data.0.organization.verifiedLegalName', 'Opa Clinic Ltd')
        ->where('organizationPayoutAccounts.data.0.organization.legalName', 'Somebody Else')
        ->where('organizationPayoutAccounts.data.0.organization.legalNameChangedSinceVerification', true));

    expect(OrganizationPayoutAccount::query()->sole()->organization->verifiedLegalName())->toBe('Opa Clinic Ltd');
});

test('each admin row says whether this administrator may review it, and a deleted organisation is marked', function () {
    [$organization, $owner] = opaOrganization();
    OrganizationPayoutAccount::factory()->create(['organization_id' => $organization->id, 'created_by_id' => $owner->id]);
    $outsider = opaPlatformAdmin();
    $insider = opaPlatformAdmin();
    $organization->admins()->attach($insider->id, ['role' => OrganizationAdminRoleEnum::admin->value]);

    $this->actingAs($outsider)->get(route('administrator.payouts', ['tab' => 'accounts']))->assertInertia(fn ($page) => $page
        ->where('organizationPayoutAccounts.data.0.canReview', true)
        ->where('organizationPayoutAccounts.data.0.canApprove', true)
        ->where('organizationPayoutAccounts.data.0.organization.isDeleted', false));
    $this->actingAs($insider)->get(route('administrator.payouts', ['tab' => 'accounts']))->assertInertia(fn ($page) => $page
        ->where('organizationPayoutAccounts.data.0.canReview', false)
        ->where('organizationPayoutAccounts.data.0.canApprove', false));

    $organization->delete();
    $this->actingAs($outsider)->get(route('administrator.payouts', ['tab' => 'accounts']))->assertInertia(fn ($page) => $page
        ->where('organizationPayoutAccounts.data.0.organization.isDeleted', true)
        ->where('organizationPayoutAccounts.data.0.canApprove', false));
});

test('an account whose submitter is no longer an owner can be rejected, not approved', function () {
    [$organization, $owner] = opaOrganization();
    $account = OrganizationPayoutAccount::factory()->create(['organization_id' => $organization->id, 'created_by_id' => $owner->id]);
    $organization->admins()->updateExistingPivot($owner->id, ['role' => OrganizationAdminRoleEnum::admin->value]);
    $platformAdmin = opaPlatformAdmin();

    $this->actingAs($platformAdmin)->get(route('administrator.payouts', ['tab' => 'accounts']))->assertInertia(fn ($page) => $page
        ->where('organizationPayoutAccounts.data.0.submitterIsOwner', false)
        ->where('organizationPayoutAccounts.data.0.canApprove', false)
        ->where('organizationPayoutAccounts.data.0.canReview', true));

    opaReview($this, $platformAdmin, $account, 'approve')->assertSessionHasErrors('alert');
    expect($account->fresh()->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value);
    opaReview($this, $platformAdmin, $account, 'reject', 'Please resubmit as an owner.')->assertSessionHasNoErrors();
    expect($account->fresh()->status)->toBe(OrganizationPayoutAccountStatusEnum::rejected->value);
});

test('the dashboard section is for providers only', function () {
    [$organization, $owner] = opaOrganization(['is_provider' => false, 'is_consumer' => true]);

    $this->actingAs($owner)->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertInertia(fn ($page) => $page->where('payoutAccount', null));
});

test('the events are append-only', function () {
    [$organization, $owner] = opaOrganization();
    $account = OrganizationPayoutAccount::factory()->create(['organization_id' => $organization->id]);
    $event = OrganizationPayoutAccountEvent::record($account, OrganizationPayoutAccountEvent::CREATED, $owner);

    expect(fn () => $event->update(['reason' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => $event->delete())->toThrow(LogicException::class)
        ->and(fn () => DB::table('organization_payout_account_events')->where('id', $event->id)->update(['reason' => 'x']))->toThrow(QueryException::class)
        ->and(fn () => DB::table('organization_payout_account_events')->where('id', $event->id)->delete())->toThrow(QueryException::class);
    expect($event->fresh()->reason)->toBeNull();
})->group('mysql-triggers');

test('the demo seeder makes one organisation in each state, once', function () {
    $this->seed(OrganizationPayoutAccountDemoSeeder::class);
    $this->seed(OrganizationPayoutAccountDemoSeeder::class);

    $statusOf = fn (string $state) => Organization::query()->where('name', OrganizationPayoutAccountDemoSeeder::CLINIC.' -- '.$state)->sole()->payoutAccount?->status;

    expect($statusOf('New'))->toBeNull()
        ->and($statusOf('Pending'))->toBe('PENDING_REVIEW')
        ->and($statusOf('Approved'))->toBe('APPROVED')
        ->and($statusOf('Rejected'))->toBe('REJECTED')
        ->and(OrganizationPayoutAccount::query()->where('status', 'APPROVED')->sole()->isUsableForPayouts())->toBeFalse()
        ->and(OrganizationPayoutAccount::query()->where('status', 'REJECTED')->sole()->rejection_reason)->not->toBeEmpty()
        ->and(User::query()->where('username', OrganizationPayoutAccountDemoSeeder::OWNER)->count())->toBe(1);
});

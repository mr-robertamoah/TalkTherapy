<?php

use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

// SCRUM-535 (P7): a sponsoring organisation's reconciliation (page, CSV, invoice PDF) names a member only while that
// member consents, for that organisation, and never for an anonymous therapy or group. Helpers are file-local (mnc*):
// Pest runs files in parallel processes.

const MNC_THERAPY_NAME = 'Mnc private therapy name about my grief';
const MNC_SESSION_NAME = 'Mnc private session name about my diagnosis';

function mncOrganization(): array
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $owner = User::factory()->create();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

    return [$organization, $owner];
}

function mncJoin(Organization $organization, User $member, bool $consents = false): OrganizationMember
{
    $membership = $organization->members()->create(['user_id' => $member->id, 'status' => OrganizationMemberStatusEnum::active->value, 'source' => 'INVITED']);

    if ($consents) {
        $membership->forceFill(['name_shared_with_org_at' => now()])->save();
    }

    return $membership;
}

function mncMember(): User
{
    $suffix = Str::lower(Str::random(12));

    return User::factory()->create(['firstName' => 'Mncfirst', 'lastName' => 'Mnclast', 'username' => 'mnc_member_'.$suffix, 'email' => 'mnc.'.$suffix.'@example.com']);
}

function mncCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory(), 'name' => 'Dr. Mnc']);
}

function mncTherapy(User $client, Counsellor $counsellor, bool $anonymous = false): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'name' => MNC_THERAPY_NAME, 'anonymous' => $anonymous,
    ]);
}

function mncGroup(User $member, bool $groupAnonymous, bool $memberAnonymous): GroupTherapy
{
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory(), 'name' => MNC_THERAPY_NAME, 'anonymous' => $groupAnonymous]);
    DB::table('group_therapy_user')->insert([
        'group_therapy_id' => $group->id, 'user_id' => $member->id, 'anonymous' => $memberAnonymous,
        'background_story' => 'Mnc private story', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $group;
}

function mncCharge(Organization $organization, User $member, Therapy|GroupTherapy|Session $for): Transaction
{
    return Transaction::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'organization_id' => $organization->id, 'user_id' => $member->id,
        'amount' => 10000, 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value,
    ]);
}

function mncSession(Therapy|GroupTherapy $for): Session
{
    return Session::factory()->create(['for_type' => $for::class, 'for_id' => $for->id, 'name' => MNC_SESSION_NAME, 'start_time' => '2026-10-05 10:00:00', 'end_time' => '2026-10-05 11:00:00']);
}

// A settled invoice with a line per [member, session].
function mncInvoice(Organization $organization, Counsellor $counsellor, array $lines, string $periodStart = '2026-10-01'): OrganizationInvoice
{
    $invoice = OrganizationInvoice::factory()->create([
        'organization_id' => $organization->id, 'period_start' => $periodStart, 'period_end' => date('Y-m-t', strtotime($periodStart)),
        'status' => OrganizationInvoiceStatusEnum::settled->value, 'amount' => 3000, 'currency' => 'GHS',
    ]);

    foreach ($lines as [$member, $session]) {
        OrganizationInvoiceLine::factory()->create([
            'organization_invoice_id' => $invoice->id, 'session_id' => $session->id, 'user_id' => $member->id,
            'counsellor_id' => $counsellor->id, 'currency' => 'GHS',
        ]);
    }

    return $invoice;
}

function mncPage($test, Organization $organization): array
{
    $props = [];
    $test->get(route('organizations.reconciliation', ['organizationId' => $organization->id]))
        ->assertOk()
        ->assertInertia(function ($page) use (&$props) {
            $props = $page->toArray()['props'];
        });

    return $props;
}

function mncCsv($test, Organization $organization, string $section): string
{
    return $test->get(route('organizations.reconciliation.export', ['organizationId' => $organization->id, 'section' => $section]))->assertOk()->getContent();
}

// The PDF's HTML, as dompdf received it (the PDF stream itself is compressed).
function mncPdfHtml($test, Organization $organization, OrganizationInvoice $invoice): string
{
    $data = null;
    View::composer('pdf.organization-invoice', function ($view) use (&$data) {
        $data = $view->getData();
    });

    $test->get(route('organizations.reconciliation.invoice_pdf', ['organizationId' => $organization->id, 'invoiceId' => $invoice->id]))->assertOk();

    return view('pdf.organization-invoice', $data)->render();
}

function mncToggle($test, User $user, OrganizationMember $membership, mixed $share): TestResponse
{
    return $test->actingAs($user)->postJson(route('organization_members.name_sharing', ['organizationMemberId' => $membership->id]), ['share' => $share]);
}

// Everything the organisation can see: the page's lists, both CSVs and the PDF.
function mncEverything($test, User $owner, Organization $organization, OrganizationInvoice $invoice): array
{
    $test->flushSession();
    $test->actingAs($owner);
    $props = mncPage($test, $organization);

    return [
        'charge' => $props['financedTransactions']['data'][0]['memberLabel'],
        'invoice' => $props['retainerInvoices']['data'][0]['memberLabel'],
        'line' => $props['retainerInvoices']['data'][0]['lines'][0]['memberLabel'],
        'json' => json_encode([$props['financedTransactions'], $props['retainerInvoices']]),
        'csv' => mncCsv($test, $organization, 'charges').mncCsv($test, $organization, 'invoices'),
        'pdf' => mncPdfHtml($test, $organization, $invoice),
    ];
}

function mncScenario(bool $consents): array
{
    [$organization, $owner] = mncOrganization();
    $member = mncMember();
    $membership = mncJoin($organization, $member, $consents);
    $counsellor = mncCounsellor();
    $therapy = mncTherapy($member, $counsellor);
    mncCharge($organization, $member, $therapy);
    $invoice = mncInvoice($organization, $counsellor, [[$member, mncSession($therapy)]]);

    return [$organization, $owner, $member, $membership, $invoice];
}

// -- The toggle ---------------------------------------------------------------------------------------------------------

test('a membership starts without consent, and the member can turn it on and off', function () {
    [$organization] = mncOrganization();
    $member = mncMember();
    $membership = mncJoin($organization, $member);

    expect($membership->fresh()->name_shared_with_org_at)->toBeNull();
    $this->actingAs($member)->getJson(route('organizations.mine.memberships'))->assertOk()
        ->assertJsonPath('data.0.nameSharedWithOrganization', false)
        ->assertJsonPath('data.0.nameSharedSince', null);

    mncToggle($this, $member, $membership, true)->assertOk()->assertJsonPath('membership.nameSharedWithOrganization', true);
    $since = $membership->fresh()->name_shared_with_org_at;
    expect($since)->not->toBeNull();

    // On again keeps the first consent's time.
    $this->travel(5)->minutes();
    mncToggle($this, $member, $membership, true)->assertOk();
    expect($membership->fresh()->name_shared_with_org_at->equalTo($since))->toBeTrue();

    mncToggle($this, $member, $membership, false)->assertOk()->assertJsonPath('membership.nameSharedWithOrganization', false);
    expect($membership->fresh()->name_shared_with_org_at)->toBeNull();
});

test('only the member can change their consent; anyone else\'s membership is not found', function () {
    [$organization, $owner] = mncOrganization();
    $member = mncMember();
    $membership = mncJoin($organization, $member);

    // The organisation's own owner, and another member, can't turn it on for them.
    mncToggle($this, $owner, $membership, true)->assertNotFound();
    mncToggle($this, User::factory()->create(), $membership, true)->assertNotFound();
    $this->flushSession();
    $this->actingAs($member)->postJson(route('organization_members.name_sharing', ['organizationMemberId' => 999999]), ['share' => true])->assertNotFound();
    expect($membership->fresh()->name_shared_with_org_at)->toBeNull();

    // A guest is sent to sign in; a bad value is a 422.
    auth()->logout();
    $this->flushSession();
    $this->postJson(route('organization_members.name_sharing', ['organizationMemberId' => $membership->id]), ['share' => true])->assertUnauthorized();
    mncToggle($this, $member, $membership, 'perhaps')->assertUnprocessable()->assertJsonValidationErrors('share');
    expect($membership->fresh()->name_shared_with_org_at)->toBeNull();
});

test('an ended membership can no longer turn consent on, but can always turn it off', function () {
    [$organization, $owner] = mncOrganization();
    $member = mncMember();
    $membership = mncJoin($organization, $member, consents: true);
    $membership->end($owner, null);

    mncToggle($this, $member, $membership, false)->assertOk();
    mncToggle($this, $member, $membership, true)->assertUnprocessable();
    expect($membership->fresh()->name_shared_with_org_at)->toBeNull();
});

test('changing consent is rate-limited', function () {
    [$organization] = mncOrganization();
    $member = mncMember();
    $membership = mncJoin($organization, $member);

    foreach (range(1, 10) as $i) {
        mncToggle($this, $member, $membership, $i % 2 === 0)->assertOk();
    }

    mncToggle($this, $member, $membership, true)->assertTooManyRequests();
});

test('the toggle is a CSRF-protected web route', function () {
    $route = app('router')->getRoutes()->getByName('organization_members.name_sharing');

    expect($route->methods())->toContain('POST')
        ->and($route->gatherMiddleware())->toContain('web')->toContain('auth');
});

// -- What the organisation sees -------------------------------------------------------------------------------------------

test('without consent the page, the CSVs and the PDF say "Member"', function () {
    [$organization, $owner, , , $invoice] = mncScenario(consents: false);

    $seen = mncEverything($this, $owner, $organization, $invoice);

    expect($seen['charge'])->toBe('Member')->and($seen['line'])->toBe('Member')->and($seen['invoice'])->toBe('Members');
    foreach (['json', 'csv', 'pdf'] as $where) {
        expect($seen[$where])->not->toContain('Mncfirst')->not->toContain('Mnclast');
    }
});

test('with consent the page, the CSVs and the PDF name the member -- never an invoice\'s members, nor any clinical text', function () {
    [$organization, $owner, $member, , $invoice] = mncScenario(consents: true);

    $seen = mncEverything($this, $owner, $organization, $invoice);

    expect($seen['charge'])->toBe('Mncfirst Mnclast')
        ->and($seen['line'])->toBe('Mncfirst Mnclast')
        ->and($seen['invoice'])->toBe('Members');
    foreach (['csv', 'pdf'] as $where) {
        expect($seen[$where])->toContain('Mncfirst Mnclast');
    }
    foreach (['json', 'csv', 'pdf'] as $where) {
        foreach ([$member->username, $member->email, MNC_THERAPY_NAME, MNC_SESSION_NAME, 'Mnc private story'] as $secret) {
            expect($seen[$where])->not->toContain($secret);
        }
    }
});

test('withdrawing consent takes effect at once on the page JSON, the CSVs and the PDF', function () {
    [$organization, $owner, $member, $membership, $invoice] = mncScenario(consents: true);
    expect(mncEverything($this, $owner, $organization, $invoice)['charge'])->toBe('Mncfirst Mnclast');

    $this->flushSession();
    mncToggle($this, $member, $membership, false)->assertOk();

    $seen = mncEverything($this, $owner, $organization, $invoice);
    expect($seen['charge'])->toBe('Member')->and($seen['line'])->toBe('Member');
    foreach (['json', 'csv', 'pdf'] as $where) {
        expect($seen[$where])->not->toContain('Mncfirst');
    }

    // And the JSON list the page pages through.
    $this->getJson(route('organizations.reconciliation.transactions', ['organizationId' => $organization->id]))
        ->assertOk()->assertJsonPath('data.0.memberLabel', 'Member');
});

test('a consenting member is never named for an anonymous therapy, on a charge or an invoice line', function () {
    [$organization, $owner] = mncOrganization();
    $member = mncMember();
    mncJoin($organization, $member, consents: true);
    $counsellor = mncCounsellor();
    $anonymous = mncTherapy($member, $counsellor, anonymous: true);
    mncCharge($organization, $member, $anonymous);
    mncCharge($organization, $member, mncSession($anonymous));
    $invoice = mncInvoice($organization, $counsellor, [[$member, mncSession($anonymous)]]);

    $seen = mncEverything($this, $owner, $organization, $invoice);

    expect($seen['line'])->toBe('Member');
    $this->flushSession();
    $this->actingAs($owner);
    expect(collect(mncPage($this, $organization)['financedTransactions']['data'])->pluck('memberLabel')->unique()->all())->toBe(['Member']);
    foreach (['json', 'csv', 'pdf'] as $where) {
        expect($seen[$where])->not->toContain('Mncfirst');
    }
});

test('a consenting member is never named for an anonymous group, nor a group they joined anonymously', function () {
    [$organization, $owner] = mncOrganization();
    $member = mncMember();
    mncJoin($organization, $member, consents: true);
    $counsellor = mncCounsellor();
    $anonymousGroup = mncGroup($member, groupAnonymous: true, memberAnonymous: false);
    $joinedAnonymously = mncGroup($member, groupAnonymous: false, memberAnonymous: true);
    $open = mncGroup($member, groupAnonymous: false, memberAnonymous: false);
    $notAMember = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory(), 'anonymous' => false]);

    $labels = [];
    foreach (['anonymousGroup' => $anonymousGroup, 'joinedAnonymously' => $joinedAnonymously, 'open' => $open, 'notAMember' => $notAMember] as $case => $group) {
        $labels[mncCharge($organization, $member, $group)->id] = $case;
    }
    $invoice = mncInvoice($organization, $counsellor, [
        [$member, mncSession($anonymousGroup)],
        [$member, mncSession($joinedAnonymously)],
        [$member, mncSession($open)],
    ]);

    $this->actingAs($owner);
    $props = mncPage($this, $organization);
    $byCase = collect($props['financedTransactions']['data'])->mapWithKeys(fn (array $row) => [$labels[$row['id']] => $row['memberLabel']]);
    expect($byCase->all())->toEqual(['anonymousGroup' => 'Member', 'joinedAnonymously' => 'Member', 'open' => 'Mncfirst Mnclast', 'notAMember' => 'Member']);

    expect(collect($props['retainerInvoices']['data'][0]['lines'])->pluck('memberLabel')->all())->toBe(['Member', 'Member', 'Mncfirst Mnclast']);

    $pdf = mncPdfHtml($this, $organization, $invoice);
    expect(substr_count($pdf, 'Mncfirst Mnclast'))->toBe(1);
});

test('consent given to one organisation never names the member to another', function () {
    [$consented, $consentedOwner] = mncOrganization();
    [$other, $otherOwner] = mncOrganization();
    $member = mncMember();
    mncJoin($consented, $member, consents: true);
    mncJoin($other, $member);
    $counsellor = mncCounsellor();
    $therapy = mncTherapy($member, $counsellor);
    mncCharge($consented, $member, $therapy);
    mncCharge($other, $member, mncTherapy($member, $counsellor));
    $session = mncSession($therapy);
    $consentedInvoice = mncInvoice($consented, $counsellor, [[$member, $session]]);
    $otherInvoice = mncInvoice($other, $counsellor, [[$member, mncSession($therapy)]]);

    expect(mncEverything($this, $consentedOwner, $consented, $consentedInvoice)['charge'])->toBe('Mncfirst Mnclast');

    $seen = mncEverything($this, $otherOwner, $other, $otherInvoice);
    expect($seen['charge'])->toBe('Member')->and($seen['line'])->toBe('Member');
    foreach (['json', 'csv', 'pdf'] as $where) {
        expect($seen[$where])->not->toContain('Mncfirst');
    }
});

test('another organisation\'s admin sees nothing of a consenting member\'s rows', function () {
    [$organization, , , , $invoice] = mncScenario(consents: true);
    [, $otherOwner] = mncOrganization();

    $this->actingAs($otherOwner);
    $this->get(route('organizations.reconciliation', ['organizationId' => $organization->id]))->assertRedirect(route('home'));
    $this->getJson(route('organizations.reconciliation.transactions', ['organizationId' => $organization->id]))->assertForbidden();
    $this->getJson(route('organizations.reconciliation.invoices', ['organizationId' => $organization->id]))->assertForbidden();
    $this->get(route('organizations.reconciliation.export', ['organizationId' => $organization->id, 'section' => 'charges']))->assertForbidden();
    $this->get(route('organizations.reconciliation.invoice_pdf', ['organizationId' => $organization->id, 'invoiceId' => $invoice->id]))->assertForbidden();
});

test('an anonymised account is never named, consent or not', function () {
    [$organization, $owner, $member, , $invoice] = mncScenario(consents: true);
    $member->forceFill(['anonymised_at' => now()])->saveQuietly();

    $seen = mncEverything($this, $owner, $organization, $invoice);
    expect($seen['charge'])->toBe('Member')->and($seen['line'])->toBe('Member');
});

test('consents are read per page, not per row', function () {
    [$organization, $owner] = mncOrganization();
    $counsellor = mncCounsellor();
    $queries = function () use ($organization, $owner) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($owner)->getJson(route('organizations.reconciliation.transactions', ['organizationId' => $organization->id]))->assertOk();
        $this->actingAs($owner)->getJson(route('organizations.reconciliation.invoices', ['organizationId' => $organization->id]))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $month = 0;
    $add = function () use ($organization, $counsellor, &$month) {
        $member = mncMember();
        mncJoin($organization, $member, consents: true);
        $therapy = mncTherapy($member, $counsellor);
        mncCharge($organization, $member, $therapy);
        mncCharge($organization, $member, mncGroup($member, false, false));
        mncInvoice($organization, $counsellor, [[$member, mncSession($therapy)]], sprintf('2026-%02d-01', ++$month));
    };

    $add();
    $queries(); // The first request warms up what every request shares (the session, the signed-in user).
    $one = $queries();
    $add();
    $add();
    $add();

    expect($queries())->toBe($one);
});

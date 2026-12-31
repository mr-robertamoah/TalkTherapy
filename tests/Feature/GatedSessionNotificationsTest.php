<?php

use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\GuardianVideoConsentReminderNotification;
use App\Notifications\SessionCreatedNotification;
use App\Notifications\SessionDeletedNotification;
use App\Notifications\SessionDueNotification;
use App\Notifications\SessionEndOutcomeNotification;
use App\Notifications\SessionFailedNotification;
use App\Notifications\SessionMarkedAbsentNotification;
use App\Notifications\SessionStatusChangedNotification;
use App\Notifications\SessionUpdatedNotification;
use App\Support\SessionNotice;

// SCRUM-604: a member who may not read a gated paid session (the session lists' rule, SCRUM-601) gets neutral wording
// in every session notification -- mail, database and broadcast -- never the session's name; a member who paid and the
// counsellor keep it. Decided per recipient.

const GSN_NAME = 'gsn grief and loss';

/** @return array{group: GroupTherapy, counsellor: Counsellor, unpaid: User, paid: User, session: Session} */
function gsnSetup(): array
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create(['email_verified_at' => now()])->id]);
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'status' => TherapyStatusEnum::in_session->value,
        'public' => false, 'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'max_sessions' => 5,
        'payment_data' => ['per' => 'PER_SESSION', 'amount' => 50, 'currency' => 'GHS', 'strictPaymentGate' => true, 'allowFreeHistoricalAccess' => false],
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $unpaid = User::factory()->adult()->create(['email_verified_at' => now()]);
    $paid = User::factory()->adult()->create(['email_verified_at' => now()]);
    foreach ([$unpaid, $paid] as $member) {
        $group->users()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => false, 'created_at' => now()->subMonth()]);
    }
    $session = Session::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::pending->value, 'payment_type' => 'PAID', 'type' => 'IN_PERSON', 'name' => GSN_NAME,
        'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour(),
    ]);
    Transaction::factory()->create(['for_type' => Session::class, 'for_id' => $session->id, 'user_id' => $paid->id, 'status' => 'SUCCESS', 'amount' => 5000, 'currency' => 'GHS']);

    return compact('group', 'counsellor', 'unpaid', 'paid', 'session');
}

// Everything a mail says: subject and every line.
function gsnMailText($mail): string
{
    return implode("\n", [$mail->subject, ...$mail->introLines, ...$mail->outroLines]);
}

test('every session mail names the session only to those who may read it', function (string $class) {
    $s = gsnSetup();
    $notification = new $class(Session::find($s['session']->id));

    $unpaid = gsnMailText($notification->toMail($s['unpaid']));
    expect($unpaid)->not->toContain(GSN_NAME)
        ->and($unpaid)->toContain(SessionNotice::time($s['session']));

    expect(gsnMailText($notification->toMail($s['paid'])))->toContain(GSN_NAME)
        ->and(gsnMailText($notification->toMail($s['counsellor']->user)))->toContain(GSN_NAME)
        ->and(gsnMailText($notification->toMail($s['counsellor'])))->toContain(GSN_NAME);
})->with([
    'created' => SessionCreatedNotification::class,
    'updated' => SessionUpdatedNotification::class,
    'deleted' => SessionDeletedNotification::class,
    'due' => SessionDueNotification::class,
    'status changed' => SessionStatusChangedNotification::class,
    'failed' => SessionFailedNotification::class,
]);

test('the neutral wording never says the session took place', function () {
    $s = gsnSetup();
    $s['session']->update(['status' => SessionStatusEnum::failed->value]);

    $text = gsnMailText((new SessionFailedNotification(Session::find($s['session']->id)))->toMail($s['unpaid']));

    expect($text)->toContain(__('sessions.notice.failed', ['time' => SessionNotice::time($s['session']), 'therapy' => $s['group']->name]))
        ->and(strtolower($text))->not->toContain('was held');
});

test('broadcast payloads carry the name only for those who may read the session', function (string $class) {
    $s = gsnSetup();
    $notification = new $class(Session::find($s['session']->id));

    expect($notification->toBroadcast($s['unpaid'])->data['session']['name'])->toBeNull()
        ->and($notification->toBroadcast($s['paid'])->data['session']['name'])->toBe(GSN_NAME)
        ->and($notification->toBroadcast($s['counsellor']->user)->data['session']['name'])->toBe(GSN_NAME);
})->with([
    'created' => SessionCreatedNotification::class,
    'deleted' => SessionDeletedNotification::class,
    'due' => SessionDueNotification::class,
]);

test('the marked-absent notice, in the bell and the mail, names the session only to those who may read it', function () {
    $s = gsnSetup();
    $notification = new SessionMarkedAbsentNotification(Session::find($s['session']->id));

    $saved = $notification->toArray($s['unpaid']);
    expect($saved['sessionName'])->toBe(__('sessions.notice.a_paid_session'))
        ->and(SessionMarkedAbsentNotification::present($saved)->message)->not->toContain(GSN_NAME)
        ->and(gsnMailText($notification->toMail($s['unpaid'])))->not->toContain(GSN_NAME)
        ->and($notification->toArray($s['paid'])['sessionName'])->toBe(GSN_NAME);
});

test('the session end outcome, in the bell and the mail, names the session only to those who may read it', function () {
    $s = gsnSetup();
    $notification = new SessionEndOutcomeNotification(Session::find($s['session']->id), SessionEndOutcomeNotification::AUTO_CONFIRMED);

    $saved = $notification->toArray($s['unpaid']);
    expect($saved['sessionName'])->toBe(__('sessions.notice.name', ['time' => SessionNotice::time($s['session'])]))
        ->and(gsnMailText($notification->toMail($s['unpaid'])))->not->toContain(GSN_NAME)
        ->and($notification->toArray($s['paid'])['sessionName'])->toBe(GSN_NAME)
        ->and($notification->toArray($s['counsellor']->user)['sessionName'])->toBe(GSN_NAME);
});

test('a guardian\'s video consent reminder for a gated 1:1 session does not name it', function () {
    $client = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $guardian = User::factory()->adult()->create(['email_verified_at' => now()]);
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $client->id, 'ward_was_minor_at_creation' => true]);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'public' => false,
        'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'max_sessions' => 5,
        'payment_data' => ['per' => 'PER_SESSION', 'amount' => 50, 'currency' => 'GHS', 'strictPaymentGate' => true],
    ]);
    $session = Session::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::pending->value, 'payment_type' => 'PAID', 'type' => 'ONLINE', 'name' => GSN_NAME,
        'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour(),
    ]);

    $notification = new GuardianVideoConsentReminderNotification($session, 'day');

    expect(gsnMailText($notification->toMail($guardian)))->not->toContain(GSN_NAME)
        ->and($notification->toBroadcast($guardian)->data['session']['name'])->toBeNull();
});

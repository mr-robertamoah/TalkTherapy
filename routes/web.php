<?php

use App\Http\Controllers\AboutController;
use App\Http\Controllers\AcceptTermsController;
use App\Http\Controllers\AdminAccountSetupController;
use App\Http\Controllers\AdminAccountSetupLogController;
use App\Http\Controllers\AdminContentAccessController;
use App\Http\Controllers\AdminCounsellorFeeWaiverController;
use App\Http\Controllers\AdminCounsellorRecognitionController;
use App\Http\Controllers\AdminEmergencyNumberController;
use App\Http\Controllers\AdminHelpRequestController;
use App\Http\Controllers\AdministratorController;
use App\Http\Controllers\AdminOrganizationBillingController;
use App\Http\Controllers\AdminOrganizationController;
use App\Http\Controllers\AdminOrganizationPayoutAccountController;
use App\Http\Controllers\AdminOrganizationPayoutController;
use App\Http\Controllers\AdminPayoutController;
use App\Http\Controllers\AdminPeoplePickerController;
use App\Http\Controllers\AdminPlatformFeeWaiverController;
use App\Http\Controllers\AdminPlatformSettingsController;
use App\Http\Controllers\AdminRefundRequestController;
use App\Http\Controllers\AdminReportController;
use App\Http\Controllers\AdminRequestController;
use App\Http\Controllers\AdminSafeguardingExceptionController;
use App\Http\Controllers\AdminSafetyFlagController;
use App\Http\Controllers\AdminSessionEndReviewController;
use App\Http\Controllers\AdminSupportMessageController;
use App\Http\Controllers\AdminSuspensionController;
use App\Http\Controllers\CounsellorController;
use App\Http\Controllers\CounsellorDashboardController;
use App\Http\Controllers\CounsellorEarningHistoryController;
use App\Http\Controllers\CounsellorOpenToOffersController;
use App\Http\Controllers\CounsellorPricingController;
use App\Http\Controllers\CounsellorRecognitionConsentController;
use App\Http\Controllers\DiscussionController;
use App\Http\Controllers\GroupTherapyController;
use App\Http\Controllers\GroupVideoConsentController;
use App\Http\Controllers\GuardianHubController;
use App\Http\Controllers\GuardianPaymentAskController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\HelpRequestController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\JournalController;
use App\Http\Controllers\JournalExportController;
use App\Http\Controllers\LinkController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MySessionsController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrganizationAdminController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\OrganizationCounsellorCompensationController;
use App\Http\Controllers\OrganizationCounsellorController;
use App\Http\Controllers\OrganizationJoinLinkController;
use App\Http\Controllers\OrganizationMemberBillingConfigController;
use App\Http\Controllers\OrganizationMemberController;
use App\Http\Controllers\OrganizationPaymentInstrumentController;
use App\Http\Controllers\OrganizationPayoutAccountController;
use App\Http\Controllers\OrganizationPayoutController;
use App\Http\Controllers\OrganizationReconciliationController;
use App\Http\Controllers\OrganizationReconciliationExportController;
use App\Http\Controllers\OrganizationRevenueController;
use App\Http\Controllers\PaymentHistoryController;
use App\Http\Controllers\PaymentReceiptController;
use App\Http\Controllers\PayoutController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\PreferenceController;
use App\Http\Controllers\PrivacyController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\SafetyFlagController;
use App\Http\Controllers\SafetyNoticeController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SessionRecordingController;
use App\Http\Controllers\SessionRecordingPlaybackController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\SupportMessageController;
use App\Http\Controllers\SuspensionController;
use App\Http\Controllers\TermsController;
use App\Http\Controllers\TherapyController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\VideoConsentController;
use App\Http\Controllers\VideoSessionController;
use App\Http\Controllers\WardPayablesController;
use App\Http\Controllers\YourDataController;
use App\Http\Controllers\YourDataDownloadController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::get('/', [HomeController::class, 'goHome'])
    ->name('home');
Route::get('/about', AboutController::class)
    ->name('about');
// SCRUM-361
Route::get('/privacy', PrivacyController::class)->name('privacy');
// SCRUM-586: the Terms of service -- for everyone; and, signed in, agreeing to them (RequireTermsAcceptance sends there).
Route::get('/terms', TermsController::class)->name('terms');
Route::middleware('auth')->group(function () {
    Route::get('/terms/accept', [AcceptTermsController::class, 'show'])->name('terms.accept.show');
    Route::post('/terms/accept', [AcceptTermsController::class, 'store'])->name('terms.accept.store')->middleware('throttle:20,1,terms.accept.store');
});
// SCRUM-580 (SCRUM-560 M2): sending a "Contact us" message -- guests and signed-in people (moved from the API).
Route::post('/support/messages', [SupportMessageController::class, 'store'])->name('support.messages.store')->middleware('throttle:contact-messages');
// SCRUM-583 (SCRUM-560 M5): the help and support page -- guests and signed-in people (/help/* is urgent help, SCRUM-33).
Route::get('/support', SupportController::class)->name('support');
Route::get('/public-therapies', function () {
    return Inertia::render('PublicTherapies');
})->name('public.therapies');

Route::get('/therapies/{therapyId}', [TherapyController::class, 'getTherapy'])->name('therapies.get');
Route::get('/group-therapies/{groupTherapyId}', [GroupTherapyController::class, 'getGroupTherapy'])->name('group.therapies.get');

Route::get('/counsellor/{counsellorId}/verify-email/{hash}', [CounsellorController::class, 'verifyEmail'])
    ->middleware(['signed', 'throttle:6,1,counsellor.verification.verify'])
    ->name('counsellor.verification.verify');
// SCRUM-213/TT-2.6b: a counsellor's own cross-therapy session calendar -- must be registered
// before the /counsellor/{counsellorId} route below, or "calendar" gets swallowed as a
// counsellorId route parameter instead (Laravel matches routes in registration order).
Route::middleware('auth')->get('/counsellor/calendar', [SessionController::class, 'calendar'])->name('counsellor.calendar');
// SCRUM-391: before /counsellor/{counsellorId}, like the calendar.
Route::middleware('auth')->get('/counsellor/dashboard', CounsellorDashboardController::class)->name('counsellor.dashboard');
// SCRUM-501: private therapies open to offers, for a counsellor who may take on clients (JSON, paged).
Route::middleware(['auth', 'throttle:60,1,counsellor.open_to_offers'])->get('/counsellor/open-to-offers', CounsellorOpenToOffersController::class)->name('counsellor.open_to_offers');
// SCRUM-547 (security review): public and unauthenticated, and each view now resolves revenue-share terms -- bounded.
Route::get('/counsellor/{counsellorId}', [CounsellorController::class, 'show'])->name('counsellor.show')->middleware('throttle:120,1,counsellor.show');
// SCRUM-522 (UI-13): a counsellor's own settings page (profile and pricing, verification, payouts, account) -- the owner only.
Route::middleware('auth')->get('/counsellor/{counsellorId}/settings', [CounsellorController::class, 'settings'])->name('counsellor.settings')->whereNumber('counsellorId')->middleware('throttle:60,1,counsellor.settings');
// SCRUM-532: the counsellor's full earnings and payouts history, a payout's own earnings, and a CSV of either -- the
// owner only, refused like the settings page (ShowCounsellorEarningHistoryRequest). The CSV is held to 5 a minute.
Route::middleware('auth')->prefix('/counsellor/{counsellorId}')->whereNumber('counsellorId')->group(function () {
    Route::get('/earnings', [CounsellorEarningHistoryController::class, 'index'])->name('counsellor.earnings')->middleware('throttle:60,1,counsellor.earnings');
    Route::get('/earnings/export', [CounsellorEarningHistoryController::class, 'export'])->name('counsellor.earnings.export')->middleware('throttle:5,1,counsellor.earnings.export');
    Route::get('/payouts/{payoutId}/earnings', [CounsellorEarningHistoryController::class, 'payoutEarnings'])->name('counsellor.payouts.earnings')->whereNumber('payoutId')->middleware('throttle:60,1,counsellor.payouts.earnings');
});

Route::get('/posts/{postId}', [PostController::class, 'getPost'])->name('posts.get');

// SCRUM-33: the "I need help now" dialog's emergency numbers -- for everyone, signed in or not.
Route::get('/help/emergency-numbers', [HelpController::class, 'emergencyNumbers'])->name('help.emergency_numbers')->middleware('throttle:60,1,help.emergency_numbers');

// SCRUM-479: choosing the language the app is shown in -- for everyone, signed in or not.
Route::post('/locale', [LocaleController::class, 'update'])->name('locale.update')->middleware('throttle:20,1,locale.update');

// SCRUM-399: a counsellor's devices for urgent help web push (JSON, their own only). Removing this device is
// open to a suspended account too.
Route::middleware('auth')->prefix('push/subscriptions')->name('push.subscriptions.')->group(function () {
    Route::get('/', [PushSubscriptionController::class, 'index'])->name('index')->middleware('throttle:30,1,push.subscriptions.index');
    Route::post('/', [PushSubscriptionController::class, 'store'])->name('store')->middleware('throttle:10,1,push.subscriptions.store');
    Route::post('/current/remove', [PushSubscriptionController::class, 'destroyCurrent'])->name('destroy_current')->middleware('throttle:20,1,push.subscriptions.destroy_current');
    Route::delete('/{device}', [PushSubscriptionController::class, 'destroy'])->name('destroy')->whereNumber('device')->middleware('throttle:20,1,push.subscriptions.destroy');
});

// SCRUM-39: the notification center (JSON). Not open to a suspended account.
Route::middleware('auth')->prefix('notifications')->name('notifications.')->group(function () {
    Route::get('/', [NotificationController::class, 'index'])->name('index')->middleware('throttle:60,1,notifications.index');
    Route::get('/count', [NotificationController::class, 'count'])->name('count')->middleware('throttle:120,1,notifications.count');
    Route::post('/read-all', [NotificationController::class, 'readAll'])->name('read_all')->middleware('throttle:30,1,notifications.read_all');
    // TT-5.4d: how long the person's notifications are kept (their profile).
    Route::post('/retention', [NotificationController::class, 'retention'])->name('retention')->middleware('throttle:10,1,notifications.retention');
    // SCRUM-40: email and in-app, per kind of notification.
    Route::post('/channels', [NotificationController::class, 'channels'])->name('channels')->middleware('throttle:10,1,notifications.channels');
    Route::post('/{notification}/read', [NotificationController::class, 'read'])->name('read')->whereUuid('notification')->middleware('throttle:60,1,notifications.read');
});

// SCRUM-32 (TT-4.3c): the signed-in person's persistent safety notice (open to a suspended account too).
Route::middleware(['auth', 'safety_flags'])->group(function () {
    Route::get('/safety-notice', [SafetyNoticeController::class, 'current'])->name('safety_notice.current')->middleware('throttle:60,1,safety_notice.current');
    Route::post('/safety-notice/{notice}/dismiss', [SafetyNoticeController::class, 'dismiss'])->name('safety_notice.dismiss')->whereUuid('notice')->middleware('throttle:30,1,safety_notice.dismiss');
});

// SCRUM-33: the quick help chat (signed in; open to a suspended account too -- see
// EnsureAccountIsNotSuspended). JSON, apart from the chat page.
Route::middleware('auth')->prefix('help')->name('help.')->group(function () {
    Route::get('/requests/current', [HelpRequestController::class, 'current'])->name('requests.current')->middleware('throttle:60,1,help.requests.current');
    Route::post('/requests', [HelpRequestController::class, 'store'])->name('requests.store')->middleware('throttle:10,1,help.requests.store');
    Route::get('/requests/{helpRequest}', [HelpRequestController::class, 'show'])->name('requests.show')->whereNumber('helpRequest')->middleware('throttle:120,1,help.requests.show');
    Route::post('/requests/{helpRequest}/cancel', [HelpRequestController::class, 'cancel'])->name('requests.cancel')->whereNumber('helpRequest')->middleware('throttle:20,1,help.requests.cancel');
    Route::post('/requests/{helpRequest}/accept', [HelpRequestController::class, 'accept'])->name('requests.accept')->whereNumber('helpRequest')->middleware('throttle:20,1,help.requests.accept');
    Route::post('/requests/{helpRequest}/end', [HelpRequestController::class, 'end'])->name('requests.end')->whereNumber('helpRequest')->middleware('throttle:20,1,help.requests.end');
    Route::get('/requests/{helpRequest}/messages', [HelpRequestController::class, 'messages'])->name('requests.messages')->whereNumber('helpRequest')->middleware('throttle:120,1,help.requests.messages');
    Route::post('/requests/{helpRequest}/messages', [HelpRequestController::class, 'sendMessage'])->name('requests.messages.store')->whereNumber('helpRequest')->middleware('throttle:60,1,help.requests.messages.store');
    // TT-4.4c: the counsellor in an ended chat invites the person to a regular therapy (not open to a
    // suspended account -- not in EnsureAccountIsNotSuspended's list).
    Route::post('/requests/{helpRequest}/invite', [HelpRequestController::class, 'invite'])->name('requests.invite')->whereNumber('helpRequest')->middleware('throttle:10,1,help.requests.invite');
    // SCRUM-398: a counsellor reports the request -- the one who answered, or one it is ringing (not open to a
    // suspended account -- not in EnsureAccountIsNotSuspended's list).
    Route::post('/requests/{helpRequest}/report', [HelpRequestController::class, 'report'])->name('requests.report')->whereNumber('helpRequest')->middleware('throttle:10,1,help.requests.report');
    // SCRUM-32: the counsellor who answered raises a safety flag for the person (not open to a suspended account).
    Route::post('/requests/{helpRequest}/safety-flag', [SafetyFlagController::class, 'storeForHelpChat'])->name('requests.safety_flag')->whereNumber('helpRequest')->middleware(['safety_flags', 'throttle:10,1,help.requests.safety_flag']);
    Route::get('/requests/{helpRequest}/safety-flags', [SafetyFlagController::class, 'statusesForHelpChat'])->name('requests.safety_flags')->whereNumber('helpRequest')->middleware(['safety_flags', 'throttle:60,1,help.requests.safety_flags']);
    Route::get('/chat/{helpRequest}', [HelpRequestController::class, 'page'])->name('chat')->whereNumber('helpRequest');
    Route::get('/requests/ringing', [HelpRequestController::class, 'ringing'])->name('requests.ringing')->middleware('throttle:30,1,help.requests.ringing');
    Route::post('/availability', [HelpRequestController::class, 'availability'])->name('availability')->middleware('throttle:10,1,help.availability');
});

Route::middleware('auth')->group(function () {

    Route::get('/links/{uuid}', [LinkController::class, 'performAction'])->name('links.get')->middleware('throttle:60,1,links.get');

    Route::get('/discussions/{discussionId}/chat', [DiscussionController::class, 'showChat'])->name('discussions.chat');

    Route::get('/administrator', [AdministratorController::class, 'show'])->name('administrator')->middleware('admin');
    // SCRUM-387: the admin area's own pages -- the old /administrator tabs, each with a URL now, and
    // the "requests to resolve" queue. The `admin` middleware refuses a non-admin (the controllers
    // check again). SCRUM-555 (security review): every paged admin list page is throttled like the admin JSON routes
    // (60 a minute each) -- paging and filtering are partial reloads of the same GET. 120 for the pages that reload
    // several lists, or reload on websocket events, through that same route (devops review).
    Route::middleware('admin')->group(function () {
        Route::get('/administrator/requests', [AdminRequestController::class, 'index'])->name('administrator.requests')->middleware('throttle:60,1,administrator.requests');
        Route::get('/administrator/users', [AdministratorController::class, 'users'])->name('administrator.users')->middleware('throttle:60,1,administrator.users');
        Route::get('/administrator/counsellors', [AdministratorController::class, 'counsellors'])->name('administrator.counsellors')->middleware('throttle:60,1,administrator.counsellors');
        // SCRUM-577 (SCRUM-573 M4): every guardianship (the "Link guardian" button is a super administrator's).
        Route::get('/administrator/guardianships', [AdministratorController::class, 'guardianships'])->name('administrator.guardianships')->middleware('throttle:60,1,administrator.guardianships');
        // SCRUM-578 (SCRUM-573 M5): the account-setup log -- super administrators only (a 403 for any other administrator).
        Route::get('/administrator/account-setup-log', [AdminAccountSetupLogController::class, 'index'])->name('administrator.account_setup_log')->middleware('throttle:60,1,administrator.account_setup_log');
        // SCRUM-491: every therapy, to delete one from here (the delete itself is therapies.delete / group.therapies.delete).
        Route::get('/administrator/therapies', [AdministratorController::class, 'therapies'])->name('administrator.therapies')->middleware('throttle:60,1,administrator.therapies');
        Route::get('/administrator/counsellor-verification', [AdministratorController::class, 'counsellorVerification'])->name('administrator.counsellor_verification')->middleware('throttle:120,1,administrator.counsellor_verification');
        // SCRUM-600: every organisation route is behind `organizations` (a 404 while ORGANIZATIONS_ENABLED is off).
        Route::middleware('organizations')->group(function () {
            // SCRUM-526: every organisation, and one organisation's page (where its verification is decided).
            Route::get('/administrator/organizations', [AdminOrganizationController::class, 'index'])->name('administrator.organizations')->middleware('throttle:60,1,administrator.organizations');
            Route::get('/administrator/organizations/{organization}', [AdminOrganizationController::class, 'show'])->name('administrator.organizations.show')->whereNumber('organization');
        });
        Route::get('/administrator/testimonials', [AdministratorController::class, 'testimonials'])->name('administrator.testimonials')->middleware('throttle:60,1,administrator.testimonials');
        Route::get('/administrator/how-tos', [AdministratorController::class, 'howTos'])->name('administrator.how_tos')->middleware('throttle:60,1,administrator.how_tos');
        // SCRUM-33 (TT-4.4b): the urgent help queue.
        Route::get('/administrator/help-requests', [AdminHelpRequestController::class, 'index'])->name('administrator.help_requests')->middleware('throttle:120,1,administrator.help_requests');
        Route::get('/administrator/help-requests/queue', [AdminHelpRequestController::class, 'queue'])->name('admin.help_requests.queue')->middleware('throttle:60,1,admin.help_requests.queue');
        Route::post('/administrator/help-requests/{helpRequest}/ring', [AdminHelpRequestController::class, 'ringAgain'])->name('admin.help_requests.ring')->whereNumber('helpRequest')->middleware('throttle:20,1,admin.help_requests.ring');
        Route::post('/administrator/help-requests/{helpRequest}/ring-counsellor', [AdminHelpRequestController::class, 'ringCounsellor'])->name('admin.help_requests.ring_counsellor')->whereNumber('helpRequest')->middleware('throttle:20,1,admin.help_requests.ring_counsellor');
        Route::post('/administrator/help-requests/{helpRequest}/close', [AdminHelpRequestController::class, 'close'])->name('admin.help_requests.close')->whereNumber('helpRequest')->middleware('throttle:20,1,admin.help_requests.close');
        Route::post('/administrator/help-requests/{helpRequest}/reveal', [AdminHelpRequestController::class, 'reveal'])->name('admin.help_requests.reveal')->whereNumber('helpRequest')->middleware('throttle:20,1,admin.help_requests.reveal');
        Route::post('/administrator/help-requests/{helpRequest}/invite', [AdminHelpRequestController::class, 'invite'])->name('admin.help_requests.invite')->whereNumber('helpRequest')->middleware('throttle:20,1,admin.help_requests.invite');
        Route::get('/administrator/help-requests/{helpRequest}/counsellors', [AdminHelpRequestController::class, 'counsellors'])->name('admin.help_requests.counsellors')->whereNumber('helpRequest')->middleware('throttle:60,1,admin.help_requests.counsellors');
        // SCRUM-32: the safety alerts (hidden until SAFETY_FLAGS_ENABLED).
        Route::middleware('safety_flags')->group(function () {
            Route::get('/administrator/safety-flags', [AdminSafetyFlagController::class, 'index'])->name('administrator.safety_flags')->middleware('throttle:120,1,administrator.safety_flags');
            Route::get('/administrator/safety-flags/list', [AdminSafetyFlagController::class, 'list'])->name('admin.safety_flags.list')->middleware('throttle:60,1,admin.safety_flags.list');
            Route::post('/administrator/safety-flags/{flag}/acknowledge', [AdminSafetyFlagController::class, 'acknowledge'])->name('admin.safety_flags.acknowledge')->where('flag', '[0-9A-Za-z]{26}')->middleware('throttle:30,1,admin.safety_flags.acknowledge');
            Route::post('/administrator/safety-flags/{flag}/reassign', [AdminSafetyFlagController::class, 'reassign'])->name('admin.safety_flags.reassign')->where('flag', '[0-9A-Za-z]{26}')->middleware('throttle:30,1,admin.safety_flags.reassign');
            Route::post('/administrator/safety-flags/{flag}/who', [AdminSafetyFlagController::class, 'who'])->name('admin.safety_flags.who')->where('flag', '[0-9A-Za-z]{26}')->middleware('throttle:30,1,admin.safety_flags.who');
            Route::post('/administrator/safety-flags/{flag}/reason', [AdminSafetyFlagController::class, 'reason'])->name('admin.safety_flags.reason')->where('flag', '[0-9A-Za-z]{26}')->middleware('throttle:30,1,admin.safety_flags.reason');
            // TT-4.3b: the handling administrator's notes, actions and resolution.
            Route::post('/administrator/safety-flags/{flag}/notes', [AdminSafetyFlagController::class, 'note'])->name('admin.safety_flags.note')->where('flag', '[0-9A-Za-z]{26}')->middleware('throttle:30,1,admin.safety_flags.note');
            Route::post('/administrator/safety-flags/{flag}/actions', [AdminSafetyFlagController::class, 'action'])->name('admin.safety_flags.action')->where('flag', '[0-9A-Za-z]{26}')->middleware('throttle:30,1,admin.safety_flags.action');
            Route::post('/administrator/safety-flags/{flag}/notices', [AdminSafetyFlagController::class, 'notice'])->name('admin.safety_flags.notice')->where('flag', '[0-9A-Za-z]{26}')->middleware('throttle:30,1,admin.safety_flags.notice');
            Route::post('/administrator/safety-flags/{flag}/resolve', [AdminSafetyFlagController::class, 'resolve'])->name('admin.safety_flags.resolve')->where('flag', '[0-9A-Za-z]{26}')->middleware('throttle:30,1,admin.safety_flags.resolve');
        });
        // SCRUM-33: the emergency numbers (every admin sees them; a super administrator edits).
        Route::get('/administrator/emergency-numbers', [AdminEmergencyNumberController::class, 'index'])->name('administrator.emergency_numbers');
        Route::post('/administrator/emergency-numbers', [AdminEmergencyNumberController::class, 'store'])->name('admin.emergency_numbers.store')->middleware('throttle:20,1,admin.emergency_numbers.store');
        Route::post('/administrator/emergency-numbers/{number}', [AdminEmergencyNumberController::class, 'update'])->name('admin.emergency_numbers.update')->whereNumber('number')->middleware('throttle:20,1,admin.emergency_numbers.update');
        Route::post('/administrator/emergency-numbers/{number}/delete', [AdminEmergencyNumberController::class, 'destroy'])->name('admin.emergency_numbers.delete')->whereNumber('number')->middleware('throttle:20,1,admin.emergency_numbers.delete');
        // The sidebar's badges (GetAdminToDoCountsAction::badges()), as JSON: AdminLayout.vue fetches
        // them after each page, so no page waits on (or re-runs its own queries for) the counts.
        Route::get('/administrator/badges', [AdministratorController::class, 'badges'])->name('admin.badges')->middleware('throttle:60,1,admin.badges');

        // ---- SCRUM-573 account setup -----------------------------------------------------------------------------
        // A super administrator setting up accounts for people (AdminAccountSetupController): a 403 before validation for
        // anyone else, checked again by AdminAccountSetupService; every change written to the account-setup log.
        // SCRUM-574: create an adult's account (an emailed invite sets its password) and send that invite again.
        Route::post('/administrator/account-setup/users', [AdminAccountSetupController::class, 'storeUser'])->name('admin.account_setup.users.store')->middleware('throttle:10,1,admin.account_setup.users.store');
        Route::post('/administrator/account-setup/users/{userId}/invite', [AdminAccountSetupController::class, 'resendInvite'])->name('admin.account_setup.invites.resend')->whereNumber('userId')->middleware('throttle:10,1,admin.account_setup.invites.resend');
        // SCRUM-575: the account setup forms' search -- super administrators only (the Form
        // Request answers 403), at most 10 matches, never a date of birth or email.
        Route::get('/administrator/account-setup/people', AdminPeoplePickerController::class)->name('admin.account_setup.people')->middleware('throttle:60,1,admin.account_setup.people');
        // SCRUM-576: make someone a verified counsellor ("Add counsellor": an existing person or a new account), and
        // verify an existing counsellor directly ("Verify now").
        Route::post('/administrator/account-setup/counsellors', [AdminAccountSetupController::class, 'storeCounsellor'])->name('admin.account_setup.counsellors.store')->middleware('throttle:10,1,admin.account_setup.counsellors.store');
        Route::post('/administrator/account-setup/counsellors/{counsellorId}/verify', [AdminAccountSetupController::class, 'verifyCounsellor'])->name('admin.account_setup.counsellors.verify')->whereNumber('counsellorId')->middleware('throttle:10,1,admin.account_setup.counsellors.verify');
        // SCRUM-577 (SCRUM-573 M4): link a guardian to a child directly (either may be a new account, with an invite).
        Route::post('/administrator/account-setup/guardianships', [AdminAccountSetupController::class, 'storeGuardianship'])->name('admin.account_setup.guardianships.store')->middleware('throttle:10,1,admin.account_setup.guardianships.store');
        // ---- end SCRUM-573 account setup -------------------------------------------------------------------------
    });
    // TT-7.6e/SCRUM-229: admin-facing payout page -- platform-fee/minimum-payout settings form,
    // admin-on-behalf-of trigger UI, payout audit table. Settings updates return Redirect::back()
    // (Inertia's native response shape), so they live here rather than routes/api.php, matching
    // payout.trigger/payout.destination.store's own precedent (SCRUM-228).
    Route::get('/administrator/payouts', [AdminPayoutController::class, 'index'])->name('administrator.payouts')->middleware('admin')->middleware('throttle:120,1,administrator.payouts');
    // SCRUM-527: the platform fee and minimum payouts, on their own page (saved through the two routes below).
    Route::get('/administrator/platform-settings', [AdminPlatformSettingsController::class, 'index'])->name('administrator.platform_settings')->middleware('admin');
    Route::post('/administrator/settings/platform-fee', [AdminPayoutController::class, 'updatePlatformFee'])->name('admin.settings.platform-fee.update')->middleware(['admin', 'throttle:10,1,admin.settings.platform-fee.update']);
    Route::post('/administrator/settings/minimum-payout', [AdminPayoutController::class, 'updateMinimumPayoutAmounts'])->name('admin.settings.minimum-payout.update')->middleware(['admin', 'throttle:10,1,admin.settings.minimum-payout.update']);
    // TT-7.10b/SCRUM-468: platform-wide commission-free periods (a super administrator changes them; no edit route).
    Route::post('/administrator/settings/platform-fee-waivers', [AdminPlatformFeeWaiverController::class, 'store'])->name('admin.settings.platform-fee-waivers.store')->middleware(['admin', 'throttle:10,1,admin.settings.platform-fee-waivers.store']);
    Route::post('/administrator/settings/platform-fee-waivers/{waiver}/end', [AdminPlatformFeeWaiverController::class, 'end'])->name('admin.settings.platform-fee-waivers.end')->whereNumber('waiver')->middleware(['admin', 'throttle:10,1,admin.settings.platform-fee-waivers.end']);
    Route::post('/administrator/settings/platform-fee-waivers/{waiver}/delete', [AdminPlatformFeeWaiverController::class, 'destroy'])->name('admin.settings.platform-fee-waivers.delete')->whereNumber('waiver')->middleware(['admin', 'throttle:10,1,admin.settings.platform-fee-waivers.delete']);
    // SCRUM-544 (P8-4): approve or reject (with a reason) an organisation's payout account, listed on administrator.payouts.
    // A 404 until PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED is on.
    Route::post('/administrator/organization-payout-accounts/{accountId}/review', [AdminOrganizationPayoutAccountController::class, 'review'])->name('admin.organization_payout_accounts.review')->whereNumber('accountId')->middleware(['organizations', 'org_revenue_share', 'admin', 'throttle:30,1,admin.organization_payout_accounts.review']);
    // SCRUM-545 (P8-5): start a payout of an organisation's revenue share on its behalf (listed on administrator.payouts).
    // A 404 until PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED is on.
    Route::post('/administrator/organizations/{organizationId}/payouts', [AdminOrganizationPayoutController::class, 'store'])->name('admin.organization_payouts.store')->whereNumber('organizationId')->middleware(['organizations', 'org_revenue_share', 'admin', 'throttle:6,1,admin.organization_payouts.store']);
    // TT-7.11e/SCRUM-475: the platform-wide periods' history, and one counsellor's own periods (JSON list for the
    // SCRUM-474 recognition page; create, end now, delete) -- a super administrator only, a 403 before validation.
    Route::get('/administrator/settings/platform-fee-waivers/events', [AdminPlatformFeeWaiverController::class, 'events'])->name('admin.settings.platform-fee-waivers.events')->middleware(['admin', 'throttle:60,1,admin.settings.platform-fee-waivers.events']);
    Route::get('/administrator/counsellors/{counsellor}/fee-waivers', [AdminCounsellorFeeWaiverController::class, 'index'])->name('admin.counsellors.fee-waivers.index')->whereNumber('counsellor')->middleware(['admin', 'throttle:60,1,admin.counsellors.fee-waivers.index']);
    Route::post('/administrator/counsellors/{counsellor}/fee-waivers', [AdminCounsellorFeeWaiverController::class, 'store'])->name('admin.counsellors.fee-waivers.store')->whereNumber('counsellor')->middleware(['admin', 'throttle:10,1,admin.counsellors.fee-waivers.store']);
    Route::post('/administrator/counsellors/{counsellor}/fee-waivers/{waiver}/end', [AdminCounsellorFeeWaiverController::class, 'end'])->name('admin.counsellors.fee-waivers.end')->whereNumber(['counsellor', 'waiver'])->middleware(['admin', 'throttle:10,1,admin.counsellors.fee-waivers.end']);
    Route::post('/administrator/counsellors/{counsellor}/fee-waivers/{waiver}/delete', [AdminCounsellorFeeWaiverController::class, 'destroy'])->name('admin.counsellors.fee-waivers.delete')->whereNumber(['counsellor', 'waiver'])->middleware(['admin', 'throttle:10,1,admin.counsellors.fee-waivers.delete']);
    // TT-7.11d1/SCRUM-473: counsellor recognition -- decisions by a super administrator only (the FormRequests answer
    // 403 first); every decision is throttled. TT-7.11d2/SCRUM-474: the page and the suggestions JSON are for any
    // administrator; the "add a counsellor" search and the daily star caps are super-admin only.
    Route::get('/administrator/recognition', [AdminCounsellorRecognitionController::class, 'index'])->name('administrator.recognition')->middleware('admin')->middleware('throttle:120,1,administrator.recognition');
    Route::get('/administrator/recognition/counsellors', [AdminCounsellorRecognitionController::class, 'counsellors'])->name('admin.recognition.counsellors')->middleware(['admin', 'throttle:60,1,admin.recognition.counsellors']);
    Route::post('/administrator/settings/recognition-caps', [AdminCounsellorRecognitionController::class, 'updateCaps'])->name('admin.settings.recognition-caps.update')->middleware(['admin', 'throttle:10,1,admin.settings.recognition-caps.update']);
    Route::get('/administrator/recognition/suggestions', [AdminCounsellorRecognitionController::class, 'suggestions'])->name('admin.recognition.suggestions')->middleware(['admin', 'throttle:60,1,admin.recognition.suggestions']);
    Route::post('/administrator/recognition/approve', [AdminCounsellorRecognitionController::class, 'approve'])->name('admin.recognition.approve')->middleware(['admin', 'throttle:30,1,admin.recognition.approve']);
    Route::post('/administrator/recognition/skip', [AdminCounsellorRecognitionController::class, 'skip'])->name('admin.recognition.skip')->middleware(['admin', 'throttle:30,1,admin.recognition.skip']);
    Route::post('/administrator/recognition/add', [AdminCounsellorRecognitionController::class, 'add'])->name('admin.recognition.add')->middleware(['admin', 'throttle:30,1,admin.recognition.add']);

    // TT-7.3b-followup/SCRUM-245: the manual "resolve this" surface SCRUM-238 left unbuilt --
    // platform-admin only (mirrors administrator.payouts' own convention exactly). Write routes
    // throttled to match admin.settings.*'s real-effect rate, not the read-only page's default.
    Route::get('/administrator/organization-billing', [AdminOrganizationBillingController::class, 'index'])->name('administrator.organization_billing')->middleware(['organizations', 'admin'])->middleware('throttle:60,1,administrator.organization_billing');
    Route::post('/administrator/organization-invoices/{organizationInvoiceId}/retry-settlement', [AdminOrganizationBillingController::class, 'retrySettlement'])->name('admin.organization_invoices.retry_settlement')->middleware(['organizations', 'admin', 'throttle:10,1,admin.organization_invoices.retry_settlement']);
    Route::post('/administrator/organizations/{organizationId}/lift-billing-suspension', [AdminOrganizationBillingController::class, 'liftSuspension'])->name('admin.organizations.lift_billing_suspension')->middleware(['organizations', 'admin', 'throttle:10,1,admin.organizations.lift_billing_suspension']);

    // TT-7.7c/SCRUM-251: read-only list page -- approve/reject post directly to the existing
    // generic requests.respond endpoint (routes/api.php), not a route here.
    Route::get('/administrator/refund-requests', [AdminRefundRequestController::class, 'index'])->name('administrator.refund_requests')->middleware('admin')->middleware('throttle:120,1,administrator.refund_requests');

    // SCRUM-340: the complaint-review queue and per-report page. Status/party changes are Inertia
    // form posts; reading the reported conversation is a JSON route in routes/api.php.
    Route::get('/administrator/reports', [AdminReportController::class, 'index'])->name('administrator.reports')->middleware('admin')->middleware('throttle:60,1,administrator.reports');
    Route::get('/administrator/reports/{report}', [AdminReportController::class, 'show'])->name('administrator.reports.show')->whereNumber('report')->middleware('admin');
    Route::post('/administrator/reports/{report}/status', [AdminReportController::class, 'transition'])->name('admin.reports.status')->whereNumber('report')->middleware(['admin', 'throttle:30,1,admin.reports.status']);
    Route::post('/administrator/reports/{report}/party', [AdminReportController::class, 'recordParty'])->name('admin.reports.party')->whereNumber('report')->middleware(['admin', 'throttle:30,1,admin.reports.party']);
    // SCRUM-398: who asked for urgent help, on a report about their request (logged every time).
    Route::post('/administrator/reports/{report}/help-requester', [AdminReportController::class, 'revealHelpRequester'])->name('admin.reports.help_requester')->whereNumber('report')->middleware(['admin', 'throttle:20,1,admin.reports.help_requester']);
    // SCRUM-360: the admin content-read log (super admins only).
    // SCRUM-580 (SCRUM-560 M2): the support inbox -- every administrator; opening a message is recorded in the read log.
    Route::get('/administrator/support-messages', [AdminSupportMessageController::class, 'index'])->name('administrator.support_messages')->middleware(['admin', 'throttle:60,1,administrator.support_messages']);
    Route::get('/administrator/support-messages/{contact}', [AdminSupportMessageController::class, 'show'])->name('administrator.support_messages.show')->whereNumber('contact')->middleware(['admin', 'throttle:60,1,administrator.support_messages.show']);
    Route::post('/administrator/support-messages/{contact}/status', [AdminSupportMessageController::class, 'transition'])->name('administrator.support_messages.transition')->whereNumber('contact')->middleware(['admin', 'throttle:30,1,administrator.support_messages.transition']);
    // SCRUM-582 (SCRUM-560 M4): an administrator's reply, emailed to the sender.
    Route::post('/administrator/support-messages/{contact}/replies', [AdminSupportMessageController::class, 'reply'])->name('administrator.support_messages.reply')->whereNumber('contact')->middleware(['admin', 'throttle:20,1,administrator.support_messages.reply']);
    // SCRUM-558 (M5): sessions whose end waits for an administrator's decision.
    Route::get('/administrator/session-end-reviews', [AdminSessionEndReviewController::class, 'index'])->name('administrator.session_end_reviews')->middleware(['admin', 'throttle:60,1,administrator.session_end_reviews']);
    Route::get('/administrator/session-end-reviews/{review}', [AdminSessionEndReviewController::class, 'show'])->name('administrator.session_end_reviews.show')->where('review', '[0-9A-Za-z]{26}')->middleware(['admin', 'throttle:60,1,administrator.session_end_reviews.show']);
    Route::post('/administrator/session-end-reviews/{review}/decision', [AdminSessionEndReviewController::class, 'decide'])->name('administrator.session_end_reviews.decide')->where('review', '[0-9A-Za-z]{26}')->middleware(['admin', 'throttle:20,1,administrator.session_end_reviews.decide']);
    Route::get('/administrator/content-accesses', [AdminContentAccessController::class, 'index'])->name('administrator.content-accesses')->middleware('admin')->middleware('throttle:60,1,administrator.content-accesses');
    // SCRUM-359: suspensions -- applied from a resolved report, lifted early, appeals decided.
    Route::get('/administrator/suspensions', [AdminSuspensionController::class, 'index'])->name('administrator.suspensions')->middleware('admin')->middleware('throttle:60,1,administrator.suspensions');
    Route::post('/administrator/reports/{report}/suspensions', [AdminSuspensionController::class, 'apply'])->name('admin.suspensions.apply')->whereNumber('report')->middleware(['admin', 'throttle:30,1,admin.suspensions.apply']);
    Route::post('/administrator/suspensions/{suspension}/lift', [AdminSuspensionController::class, 'lift'])->name('admin.suspensions.lift')->whereNumber('suspension')->middleware(['admin', 'throttle:30,1,admin.suspensions.lift']);
    Route::post('/administrator/suspensions/{suspension}/appeal', [AdminSuspensionController::class, 'decideAppeal'])->name('admin.suspensions.appeal')->whereNumber('suspension')->middleware(['admin', 'throttle:30,1,admin.suspensions.appeal']);
    // SCRUM-381: safeguarding exceptions for minors paused for a missing guardian -- every admin
    // sees them; only the super administrator grants, renews (the same route) or ends one.
    Route::get('/administrator/safeguarding-exceptions', [AdminSafeguardingExceptionController::class, 'index'])->name('administrator.safeguarding_exceptions')->middleware('admin')->middleware('throttle:120,1,administrator.safeguarding_exceptions');
    Route::post('/administrator/safeguarding-exceptions/wards/{ward}', [AdminSafeguardingExceptionController::class, 'grant'])->name('admin.safeguarding_exceptions.grant')->whereNumber('ward')->middleware(['admin', 'throttle:30,1,admin.safeguarding_exceptions.grant']);
    Route::post('/administrator/safeguarding-exceptions/{exception}/end', [AdminSafeguardingExceptionController::class, 'end'])->name('admin.safeguarding_exceptions.end')->whereNumber('exception')->middleware(['admin', 'throttle:30,1,admin.safeguarding_exceptions.end']);
    // SCRUM-359: the only pages a suspended account can reach (EnsureAccountIsNotSuspended).
    Route::get('/suspended', [SuspensionController::class, 'show'])->name('suspended.show');
    Route::post('/suspended/{suspension}/appeal', [SuspensionController::class, 'appeal'])->name('suspended.appeal')->whereNumber('suspension')->middleware('throttle:10,1,suspended.appeal');

    Route::get('/therapies', [TherapyController::class, 'show'])->name('therapies');
    Route::get('/therapies/{therapyId}/chat', [TherapyController::class, 'chat'])->name('therapies.chat');
    Route::patch('/therapies/{therapyId}', [TherapyController::class, 'updateTherapy'])->name('therapies.update');
    // SCRUM-221/TT-7.5a: separate from therapies.update above -- the assigned counsellor can
    // never reach that route (EnsureCanUpdateTherapyAction has no branch for a counsellor merely
    // assigned via counsellor_id), and this narrower one deliberately doesn't need it to, since
    // EnsureCanSetStrictPaymentGateAction is a complete, self-contained authorization check.
    // Throttled (unlike its sibling above, which has none) simply because it's new and this
    // codebase's convention leans toward throttling newly-added write endpoints by default,
    // not because of any specific abuse concern the sibling route lacks.
    Route::patch('/therapies/{therapyId}/strict-payment-gate', [TherapyController::class, 'updateStrictPaymentGate'])->name('therapies.strict_payment_gate.update')->middleware('throttle:30,1,therapies.strict_payment_gate.update');
    // SCRUM-616: a client turning their organisation's retainer cover down for one therapy ("I'll pay for this therapy myself").
    Route::post('/therapies/{therapyId}/organization-cover/decline', [TherapyController::class, 'declineOrganizationCover'])->name('therapies.organization_cover.decline')->whereNumber('therapyId')->middleware(['organizations', 'throttle:10,1,therapies.organization_cover.decline']);
    // SCRUM-500 (TT-4.43b): a minor client's active guardian turns "open to offers" (and the story) off -- off only. Separate from
    // therapies.update for the same reason as the route above (TherapyService::closeToOffersAsGuardian()).
    Route::patch('/therapies/{therapyId}/open-to-offers', [TherapyController::class, 'closeToOffersAsGuardian'])->name('therapies.open_to_offers.close')->middleware('throttle:30,1,therapies.open_to_offers.close');
    // SCRUM-500 (review D6): the guardian lifts that block -- the minor may turn offers on again (nothing is turned on).
    Route::delete('/therapies/{therapyId}/open-to-offers/guardian-block', [TherapyController::class, 'allowOffersAsGuardian'])->name('therapies.open_to_offers.allow')->middleware('throttle:30,1,therapies.open_to_offers.allow');
    // TT-3.1e-f/SCRUM-285: the first HTTP-reachable surface for the guardian video-consent
    // Actions (TT-3.1e-b/c) -- see VideoConsentController's own docblock. The revoke endpoint is
    // throttled more tightly than its siblings on purpose -- SCRUM-282's own security review
    // flagged grant/revoke cycling as a real griefing risk once a route existed (repeatedly
    // force-ending an in-progress call), not just a generic new-endpoint precaution.
    Route::patch('/therapies/{therapyId}/video-consent-mode', [VideoConsentController::class, 'updateMode'])->name('therapies.video_consent.mode_update')->middleware('throttle:30,1,therapies.video_consent.mode_update');
    Route::post('/therapies/{therapyId}/video-consent', [VideoConsentController::class, 'grant'])->name('therapies.video_consent.grant')->middleware('throttle:30,1,therapies.video_consent.grant');
    // Named limiter, not throttle:10,1 -- keyed by ward, not by user/IP, since a ward can have
    // multiple guardians (see RouteServiceProvider's own comment on this limiter).
    Route::delete('/therapies/{therapyId}/video-consent', [VideoConsentController::class, 'revoke'])->name('therapies.video_consent.revoke')->middleware('throttle:video-consent-revoke');
    Route::get('/therapies/{therapyId}/video-consent/audit-trail', [VideoConsentController::class, 'auditTrail'])->name('therapies.video_consent.audit_trail')->middleware('throttle:60,1,therapies.video_consent.audit_trail');
    // SCRUM-313: a minor's video consent in a group -- their guardians answer from their ward's group list; the minor asks.
    Route::get('/group-therapies/{groupTherapyId}/video-consent', [GroupVideoConsentController::class, 'show'])->name('group.therapies.video_consent.show')->middleware('throttle:60,1,group.therapies.video_consent.show');
    Route::post('/group-therapies/{groupTherapyId}/video-consent', [GroupVideoConsentController::class, 'grant'])->name('group.therapies.video_consent.grant')->middleware('throttle:30,1,group.therapies.video_consent.grant');
    Route::delete('/group-therapies/{groupTherapyId}/video-consent/{consentId}', [GroupVideoConsentController::class, 'revoke'])->name('group.therapies.video_consent.revoke')->middleware('throttle:10,1,group.therapies.video_consent.revoke');
    Route::patch('/group-therapies/{groupTherapyId}/video-consent/{consentId}', [GroupVideoConsentController::class, 'changeLevel'])->name('group.therapies.video_consent.level')->middleware('throttle:10,1,group.therapies.video_consent.level');
    Route::post('/group-therapies/{groupTherapyId}/video-consent/request', [GroupVideoConsentController::class, 'request'])->name('group.therapies.video_consent.request')->middleware('throttle:10,1,group.therapies.video_consent.request');
    Route::delete('/therapies/{therapyId}', [TherapyController::class, 'deleteTherapy'])->name('therapies.delete');
    Route::post('/therapies/{therapyId}', [TherapyController::class, 'endTherapy'])->name('therapies.end');

    Route::post('/therapies/{therapyId}/sessions', [SessionController::class, 'createSession'])->name('sessions.create');
    Route::patch('/therapies/{therapyId}/sessions/{sessionId}', [SessionController::class, 'updateSession'])->name('sessions.update');
    Route::delete('/therapies/{therapyId}/sessions/{sessionId}', [SessionController::class, 'deleteSession'])->name('sessions.delete');

    Route::get('/group-therapies/{groupTherapyId}/chat', [GroupTherapyController::class, 'chat'])->name('group.therapies.chat');
    Route::patch('/group-therapies/{groupTherapyId}', [GroupTherapyController::class, 'updateGroupTherapy'])->name('group.therapies.update');
    // TT-7.5b-b1/SCRUM-265: mirrors therapies.strict_payment_gate.update's own route -- deliberately
    // separate from group.therapies.update above, see GroupTherapyService::updateGroupTherapyPaymentGate()'s
    // own comment for why.
    Route::patch('/group-therapies/{groupTherapyId}/payment-gate', [GroupTherapyController::class, 'updateGroupTherapyPaymentGate'])->name('group.therapies.payment_gate.update')->middleware('throttle:30,1,group.therapies.payment_gate.update');
    // SCRUM-595: the creator's one-off "accepts organisation-sponsored members" choice, for a group without one yet.
    Route::patch('/group-therapies/{groupTherapyId}/organization-sponsorship', [GroupTherapyController::class, 'decideSponsoredMembers'])->name('group.therapies.organization_sponsorship')->whereNumber('groupTherapyId')->middleware(['organizations', 'throttle:10,1,group.therapies.organization_sponsorship']);
    Route::delete('/group-therapies/{groupTherapyId}', [GroupTherapyController::class, 'deleteGroupTherapy'])->name('group.therapies.delete');
    Route::post('/group-therapies/{groupTherapyId}', [GroupTherapyController::class, 'endGroupTherapy'])->name('group.therapies.end');

    // SCRUM-426: their own names -- the same names as the individual therapy's routes broke route:cache, and route()
    // could only ever give one of the two.
    Route::post('/group-therapies/{groupTherapyId}/sessions', [SessionController::class, 'createSession'])->name('group.sessions.create');
    Route::patch('/group-therapies/{groupTherapyId}/sessions/{sessionId}', [SessionController::class, 'updateSession'])->name('group.sessions.update');
    Route::delete('/group-therapies/{groupTherapyId}/sessions/{sessionId}', [SessionController::class, 'deleteSession'])->name('group.sessions.delete');

    Route::post('/sessions/{sessionId}/in_session', [SessionController::class, 'getInSession'])->name('sessions.in_session');
    Route::post('/sessions/{sessionId}/end', [SessionController::class, 'endSession'])->name('sessions.end');
    Route::post('/sessions/{sessionId}/fail', [SessionController::class, 'failSession'])->name('sessions.fail');
    Route::post('/sessions/{sessionId}/abandon', [SessionController::class, 'abandonSession'])->name('sessions.abandon');

    // TT-3.1b/SCRUM-275: join AND end both call out to the active provider's own API
    // (Daily.co/Chime -- createRoom/createMeeting, deleteRoom/deleteMeeting respectively), on top
    // of join being the strict-payment-gated entry point -- both throttled like
    // transactions.initiate.* above, for the same reason (a real external-API-calling write, not
    // just DB noise). leave is a cheap, self-scoped local write with no such concern.
    // SCRUM-367: every route below that calls the video provider shares the `video-provider` counter.
    Route::post('/sessions/{sessionId}/video/join', [VideoSessionController::class, 'join'])->name('sessions.video.join')->middleware('throttle:20,1,video-provider');
    Route::post('/sessions/{sessionId}/video/leave', [VideoSessionController::class, 'leave'])->name('sessions.video.leave');
    Route::post('/sessions/{sessionId}/video/end', [VideoSessionController::class, 'end'])->name('sessions.video.end')->middleware('throttle:20,1,video-provider');
    // SCRUM-334: no provider call, so its own counter -- a group call looks up each tile's name once.
    Route::get('/sessions/{sessionId}/video/participants/{participantKey}', [VideoSessionController::class, 'participant'])->name('sessions.video.participants.show')->middleware('throttle:120,1,sessions.video.participants.show');
    // TT-3.2b/SCRUM-309: ejects one participant via the provider's own API (like join/end above,
    // a real external-API call, not just DB noise) -- same throttle tier as those.
    Route::post('/sessions/{sessionId}/video/participants/{participantKey}/remove', [VideoSessionController::class, 'removeParticipant'])->name('sessions.video.participants.remove')->middleware('throttle:20,1,video-provider');
    // TT-3.2f-f/SCRUM-323: grant/revoke call the provider's own API (same tier as remove above);
    // raise/lower are local writes but each one broadcasts, so they're throttled too.
    Route::post('/sessions/{sessionId}/video/participants/{participantKey}/grant-speaking', [VideoSessionController::class, 'grantSpeaking'])->name('sessions.video.participants.grant_speaking')->middleware('throttle:20,1,video-provider');
    Route::post('/sessions/{sessionId}/video/participants/{participantKey}/revoke-speaking', [VideoSessionController::class, 'revokeSpeaking'])->name('sessions.video.participants.revoke_speaking')->middleware('throttle:20,1,video-provider');
    Route::post('/sessions/{sessionId}/video/hand/raise', [VideoSessionController::class, 'raiseHand'])->name('sessions.video.hand.raise')->middleware('throttle:30,1,sessions.video.hand.raise');
    Route::post('/sessions/{sessionId}/video/hand/lower', [VideoSessionController::class, 'lowerHand'])->name('sessions.video.hand.lower')->middleware('throttle:30,1,sessions.video.hand.lower');
    // TT-3.2f-h/SCRUM-325: a periodic background ping -- its own named limiter so it never eats
    // into the per-user `throttle:N,1` bucket join/raise/grant share (SCRUM-323 security F6).
    Route::post('/sessions/{sessionId}/video/speaking-activity', [VideoSessionController::class, 'speakingActivity'])->name('sessions.video.speaking_activity')->middleware('throttle:video-speaking-activity');
    // SCRUM-497: a floor carried across an automatic rejoin, given back once the browser has connected. Calls the provider,
    // so it counts on `video-provider` too, on top of its own small counter (one call per rejoin is all it needs).
    Route::post('/sessions/{sessionId}/video/speaking/resume', [VideoSessionController::class, 'resumeSpeaking'])->name('sessions.video.speaking.resume')->middleware(['throttle:10,1,sessions.video.speaking.resume', 'throttle:20,1,video-provider']);
    // SCRUM-491 (TT-3.4d): recording consent. Each its own counter, apart from `video-provider` -- a withdrawal must
    // never be refused because join/end used up a shared allowance. Asking is the tightest (it puts a question to the
    // client); there is no decline route (not agreeing is the decline).
    Route::post('/sessions/{sessionId}/video/recording', [SessionRecordingController::class, 'ask'])->name('sessions.video.recording.ask')->middleware('throttle:6,1,sessions.video.recording.ask');
    Route::post('/sessions/{sessionId}/video/recording/{recordingId}/agree', [SessionRecordingController::class, 'agree'])->name('sessions.video.recording.agree')->whereNumber('recordingId')->middleware('throttle:20,1,sessions.video.recording.agree');
    // SCRUM-492 (TT-3.4e): the call panel's refresh after a recording-changed broadcast -- a read, its own counter.
    Route::get('/sessions/{sessionId}/video/recording', [SessionRecordingController::class, 'state'])->name('sessions.video.recording.state')->middleware('throttle:60,1,sessions.video.recording.state');
    Route::post('/sessions/{sessionId}/video/recording/withdraw', [SessionRecordingController::class, 'withdraw'])->name('sessions.video.recording.withdraw')->middleware('throttle:20,1,sessions.video.recording.withdraw');
    // SCRUM-493 (TT-3.4f): a participant deletes a session's recording (a withdrawal -- the therapy page and "What we hold
    // about you", deleted therapies' sessions too); a play link (POST, valid 5 minutes); the stream it points to -- signed
    // AND signed in, re-checked on every (Range) request, on a counter of its own (120/min: a play and its seeks are a
    // handful of Range requests; review L3 lowered it from 600).
    Route::delete('/sessions/{sessionId}/recordings', [SessionRecordingController::class, 'destroy'])->name('sessions.recordings.destroy')->middleware('throttle:20,1,sessions.recordings.destroy');
    Route::post('/recordings/{recordingId}/play', [SessionRecordingPlaybackController::class, 'link'])->name('recordings.play')->whereNumber('recordingId')->middleware('throttle:30,1,recordings.play');
    Route::get('/recordings/{recordingId}/stream', [SessionRecordingPlaybackController::class, 'stream'])->name('recordings.stream')->whereNumber('recordingId')->middleware(['signed', 'throttle:120,1,recordings.stream']);
    // An administrator reviewing a complaint (logged as an admin content read).
    Route::post('/administrator/reports/{report}/recordings/{recordingId}/play', [SessionRecordingPlaybackController::class, 'adminLink'])->name('admin.reports.recordings.play')->whereNumber(['report', 'recordingId'])->middleware(['admin', 'throttle:30,1,admin.reports.recordings.play']);

    // throttle: this calls out to Paystack's own API per request, on top of being a real
    // money-initiation endpoint -- unlike most routes here, an unthrottled version is a genuine
    // abuse vector, not just noise.
    // SCRUM-367: the three Paystack initiations share one counter (one allowance across them).
    Route::post('/therapies/{therapyId}/transactions', [TransactionController::class, 'initiate'])->name('transactions.initiate.therapy')->middleware('throttle:20,1,transactions-initiate');
    Route::post('/group-therapies/{groupTherapyId}/transactions', [TransactionController::class, 'initiate'])->name('transactions.initiate.group_therapy')->middleware('throttle:20,1,transactions-initiate');
    Route::post('/sessions/{sessionId}/transactions', [TransactionController::class, 'initiate'])->name('transactions.initiate.session')->middleware('throttle:20,1,transactions-initiate');
    // SCRUM-624 (SCRUM-593 M6): a minor asks their guardians to pay for one of their places (the guardians are told once
    // per place a day -- AskGuardiansToPayAction; this throttle only caps presses).
    Route::post('/therapies/{therapyId}/guardian-payment-asks', GuardianPaymentAskController::class)->name('therapies.guardian_payment.ask')->whereNumber('therapyId')->middleware('throttle:10,1,therapies.guardian_payment.ask');
    Route::post('/group-therapies/{groupTherapyId}/guardian-payment-asks', GuardianPaymentAskController::class)->name('group.therapies.guardian_payment.ask')->whereNumber('groupTherapyId')->middleware('throttle:10,1,group.therapies.guardian_payment.ask');
    Route::post('/sessions/{sessionId}/guardian-payment-asks', GuardianPaymentAskController::class)->name('sessions.guardian_payment.ask')->whereNumber('sessionId')->middleware('throttle:10,1,sessions.guardian_payment.ask');
    Route::get('/transactions/callback', [TransactionController::class, 'callback'])->name('transactions.callback')->middleware('throttle:30,1,transactions.callback');
    // TT-7.7b/SCRUM-250: throttled like the initiate.* routes above -- not itself a money-moving
    // call, but still a client-initiated write against a specific transaction.
    Route::post('/transactions/{transactionId}/refund-request', [TransactionController::class, 'requestRefund'])->name('transactions.refund_request.store')->middleware('throttle:20,1,transactions.refund_request.store');

    // SCRUM-600: every organisation route below is behind `organizations` (a 404 while ORGANIZATIONS_ENABLED is off;
    // OrganizationRouteMiddlewareCoverageTest keeps it so).
    Route::middleware('organizations')->group(function () {
        // throttle: read-only and non-money-moving, but this is the first endpoint that lets any
        // authenticated user enumerate every verified org on the platform -- a higher cap than the
        // write endpoints below, but still bounded (security review, SCRUM-161).
        Route::get('/organizations', [OrganizationController::class, 'index'])->name('organizations.index')->middleware('throttle:60,1,organizations.index');
        Route::post('/organizations', [OrganizationController::class, 'store'])->name('organizations.store');
        Route::get('/organizations/{organizationId}', [OrganizationController::class, 'show'])->name('organizations.show');
        Route::patch('/organizations/{organizationId}', [OrganizationController::class, 'update'])->name('organizations.update')->middleware('throttle:10,1,image-uploads'); // SCRUM-192: image uploads, own counter

        // "My organizations" (SCRUM-160/TT-6.6b, SCRUM-167/TT-6.5b) -- self-scoped to the caller, no
        // throttle beyond the default web group (same reasoning as organizations.show). /mine/...
        // rather than a bare {organizationId}-shaped segment, so these paths can never collide with
        // the /organizations/{organizationId}/... routes below -- MUST stay registered before any of
        // them, including organizations.dashboard immediately below: a literal "/mine/dashboard"
        // would otherwise be captured by "/{organizationId}/dashboard" with organizationId="mine"
        // (caught by MyOrganizationsControllerTest when organizations.mine.dashboard was first added
        // after organizations.dashboard instead of before it).
        Route::get('/organizations/mine/counsellor-affiliations', [OrganizationController::class, 'myCounsellorAffiliations'])->name('organizations.mine.counsellor_affiliations');
        Route::get('/organizations/mine/memberships', [OrganizationController::class, 'myMemberships'])->name('organizations.mine.memberships');
        Route::get('/organizations/mine/administered', [OrganizationController::class, 'myAdministeredOrganizations'])->name('organizations.mine.administered');
        Route::get('/organizations/mine/dashboard', [OrganizationController::class, 'myOrganizationsDashboard'])->name('organizations.mine.dashboard');
        Route::get('/organizations/mine/requests', [OrganizationController::class, 'myOrganizationRequestQueue'])->name('organizations.mine.requests');
        Route::get('/organizations/mine/applications', [OrganizationController::class, 'myPendingMemberApplications'])->name('organizations.mine.applications');

        // Org admin dashboard page (SCRUM-165/TT-6.5a) -- the browser-navigable Inertia page;
        // organizations.show above stays the JSON-only API endpoint, unchanged.
        Route::get('/organizations/{organizationId}/dashboard', [OrganizationController::class, 'dashboard'])->name('organizations.dashboard');

        // Admin-only org-scoped lists (SCRUM-159/TT-6.6a) -- no throttle beyond the default web
        // group, matching organizations.show above: an authenticated-admin-gated GET, not a
        // money/spam vector like the invite/apply routes below.
        Route::get('/organizations/{organizationId}/members', [OrganizationMemberController::class, 'index'])->name('organizations.members.index');
        Route::get('/organizations/{organizationId}/counsellors', [OrganizationCounsellorController::class, 'index'])->name('organizations.counsellors.index');
        Route::get('/organizations/{organizationId}/requests', [OrganizationController::class, 'requestQueue'])->name('organizations.requests.index');
        // SCRUM-415: the organisation's join links, and revoking one -- admin-gated like the lists above.
        Route::get('/organizations/{organizationId}/join-links', [OrganizationJoinLinkController::class, 'index'])->name('organizations.join_links.index')->middleware('throttle:60,1,organizations.join_links.index');
        Route::post('/organizations/{organizationId}/join-links/{linkId}/revoke', [OrganizationJoinLinkController::class, 'revoke'])->name('organizations.join_links.revoke')->middleware('throttle:30,1,organizations.join_links.revoke');

        // Org-admin reconciliation view (SCRUM-241/TT-7.3b-j) -- admin-gated like the 3 routes above,
        // but throttled (security-engineer finding): unlike a membership/counsellor roster, this
        // surfaces real transaction amounts, counsellor compensation splits, and payout status --
        // matching organizations.index's own more conservative precedent for exactly this reasoning
        // ("the first endpoint that lets any authenticated user enumerate/see something sensitive"),
        // not the plain-roster routes' unthrottled default. reconciliation is the browser-navigable
        // Inertia page, .transactions/.invoices are the dedicated JSON list endpoints its own
        // pagination continues against (mirrors organizations.dashboard's own page-plus-JSON split).
        Route::get('/organizations/{organizationId}/reconciliation', [OrganizationReconciliationController::class, 'index'])->name('organizations.reconciliation')->middleware('throttle:60,1,organizations.reconciliation');
        Route::get('/organizations/{organizationId}/reconciliation/transactions', [OrganizationReconciliationController::class, 'transactions'])->name('organizations.reconciliation.transactions')->middleware(['no_store', 'throttle:60,1,organizations.reconciliation.transactions']);
        Route::get('/organizations/{organizationId}/reconciliation/invoices', [OrganizationReconciliationController::class, 'invoices'])->name('organizations.reconciliation.invoices')->middleware(['no_store', 'throttle:60,1,organizations.reconciliation.invoices']);
        // SCRUM-533: the two JSON lists (amounts, refunds) are never cached by a browser or proxy, errors included.
        // The reconciliation page's exports, for the same admins -- either list as CSV (the filters in force) and a
        // settled retainer invoice's PDF statement. Built in memory on each request, so throttled well below the page's rate.
        Route::get('/organizations/{organizationId}/reconciliation/export/{section}', [OrganizationReconciliationExportController::class, 'csv'])->whereIn('section', ['charges', 'invoices'])->name('organizations.reconciliation.export')->middleware('throttle:10,1,organizations.reconciliation.export');
        Route::get('/organizations/{organizationId}/reconciliation/invoices/{invoiceId}/pdf', [OrganizationReconciliationExportController::class, 'invoicePdf'])->whereNumber('invoiceId')->name('organizations.reconciliation.invoice_pdf')->middleware('throttle:10,1,organizations.reconciliation.invoice_pdf');

        // Org-admin payment-instrument onboarding UI (SCRUM-240/TT-7.3b-i) -- index is the
        // browser-navigable Inertia page (admin-gated, throttled like reconciliation above since it
        // discloses masked card details); initiate starts the real Paystack checkout redirect that
        // captures a reusable card authorization, throttled at the same rate as the other
        // real-money-movement transactions.initiate.* routes above, not reconciliation's read-only rate.
        Route::get('/organizations/{organizationId}/payment-instrument', [OrganizationPaymentInstrumentController::class, 'index'])->name('organizations.payment_instrument')->middleware('throttle:60,1,organizations.payment_instrument');
        Route::post('/organizations/{organizationId}/payment-instrument', [OrganizationPaymentInstrumentController::class, 'initiate'])->name('organizations.payment_instrument.initiate')->middleware('throttle:20,1,organizations.payment_instrument.initiate');

        // SCRUM-544 (P8-4): an owner adds or changes the organisation's payout account (shown on organizations.dashboard).
        // Each call resolves the account with Paystack, so it is throttled like payout.destination.store. A 404 until
        // PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED is on.
        Route::post('/organizations/{organizationId}/payout-account', [OrganizationPayoutAccountController::class, 'store'])->name('organizations.payout_account.store')->whereNumber('organizationId')->middleware(['org_revenue_share', 'throttle:10,1,organizations.payout_account.store']);
        // SCRUM-545 (P8-5): an owner withdraws the organisation's available revenue share (shown on organizations.dashboard).
        // Throttled like payout.trigger. A 404 until PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED is on.
        Route::post('/organizations/{organizationId}/payouts', [OrganizationPayoutController::class, 'store'])->name('organizations.payouts.store')->whereNumber('organizationId')->middleware(['org_revenue_share', 'throttle:6,1,organizations.payouts.store']);
        // SCRUM-546 (P8-6): the organisation revenue page -- its revenue shares (monthly totals per counsellor), where that
        // money is, and its payouts, for its owners and admins (the actions check). Read-only, throttled like the
        // reconciliation page, never cached (money). A 404 until PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED is on.
        Route::get('/organizations/{organizationId}/revenue', [OrganizationRevenueController::class, 'index'])->name('organizations.revenue')->whereNumber('organizationId')->middleware(['no_store', 'org_revenue_share', 'throttle:60,1,organizations.revenue']);

        // throttle: uncapped, either of these could be used to spam an org's admins with invites,
        // or spam every provider org on the platform with applications (SCRUM-120 security review).
        Route::post('/organizations/{organizationId}/counsellor-invites', [OrganizationCounsellorController::class, 'invite'])->name('organizations.counsellors.invite')->middleware('throttle:30,1,organizations.counsellors.invite');
        Route::post('/organizations/{organizationId}/counsellor-applications', [OrganizationCounsellorController::class, 'apply'])->name('organizations.counsellors.apply')->middleware('throttle:30,1,organizations.counsellors.apply');

        Route::get('/organization-counsellors/{organizationCounsellorId}/compensations', [OrganizationCounsellorCompensationController::class, 'index'])->name('organization_counsellors.compensations.index');
        Route::post('/organization-counsellors/{organizationCounsellorId}/compensations', [OrganizationCounsellorCompensationController::class, 'store'])->name('organization_counsellors.compensations.store')->middleware('throttle:30,1,organization_counsellors.compensations.store');
        Route::post('/requests/{requestId}/compensation-counter-offer', [OrganizationCounsellorCompensationController::class, 'counterOffer'])->name('requests.compensation_counter_offer')->middleware('throttle:30,1,requests.compensation_counter_offer');
        Route::get('/organization-counsellors/{organizationCounsellorId}/compensations/negotiation-state', [OrganizationCounsellorCompensationController::class, 'negotiationState'])->name('organization_counsellors.compensations.negotiation_state');

        // throttle: same reasoning as the counsellor-invite/apply routes above (SCRUM-124).
        Route::post('/organizations/{organizationId}/member-invites', [OrganizationMemberController::class, 'invite'])->name('organizations.members.invite')->middleware('throttle:30,1,organizations.members.invite');
        Route::post('/organizations/{organizationId}/member-applications', [OrganizationMemberController::class, 'apply'])->name('organizations.members.apply')->middleware('throttle:30,1,organizations.members.apply');
        // SCRUM-417: the applicant takes back their own pending application.
        Route::post('/organization-member-applications/{requestId}/withdraw', [OrganizationMemberController::class, 'withdrawApplication'])->name('organizations.members.applications.withdraw')->middleware('throttle:10,1,organizations.members.applications.withdraw');

        // Owner-only co-admin management (SCRUM-163). throttle: mutating actions on shared org state,
        // same modest cap as the other Organization write routes above.
        Route::post('/organizations/{organizationId}/admins', [OrganizationAdminController::class, 'store'])->name('organizations.admins.store')->middleware('throttle:30,1,organizations.admins.store');
        Route::patch('/organizations/{organizationId}/admins/{userId}', [OrganizationAdminController::class, 'update'])->name('organizations.admins.update')->middleware('throttle:30,1,organizations.admins.update');
        Route::delete('/organizations/{organizationId}/admins/{userId}', [OrganizationAdminController::class, 'destroy'])->name('organizations.admins.destroy')->middleware('throttle:30,1,organizations.admins.destroy');

        Route::post('/organization-members/{organizationMemberId}/billing-configs', [OrganizationMemberBillingConfigController::class, 'store'])->name('organization_members.billing_configs.store')->middleware('throttle:30,1,organization_members.billing_configs.store');
        // SCRUM-519: an owner or admin ends a membership or a counsellor's affiliation (EnsureUserCanEndOrganizationAffiliationAction).
        Route::post('/organization-members/{organizationMemberId}/end', [OrganizationMemberController::class, 'end'])->name('organization_members.end')->middleware('throttle:30,1,organization_members.end');
        // SCRUM-535: a member lets their organisation see their name on what it pays for, or stops it (their own membership only).
        Route::post('/organization-members/{organizationMemberId}/name-sharing', [OrganizationMemberController::class, 'nameSharing'])->name('organization_members.name_sharing')->whereNumber('organizationMemberId')->middleware('throttle:10,1,organization_members.name_sharing');
        Route::post('/organization-counsellors/{organizationCounsellorId}/end', [OrganizationCounsellorController::class, 'end'])->name('organization_counsellors.end')->middleware('throttle:30,1,organization_counsellors.end');
    });

    Route::get('/preferences', [PreferenceController::class, 'show'])->name('preferences');
    Route::post('/preferences', [PreferenceController::class, 'set'])->name('preferences.set');

    // Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');

    Route::post('/counsellor/{counsellorId}', [CounsellorController::class, 'updateCounsellor'])->name('counsellor.update')->middleware('throttle:30,1,counsellor-update'); // SCRUM-192: image uploads (shared by the four profile forms, so roomier), own counter
    Route::post('/counsellor/{counsellorId}/pricings', [CounsellorPricingController::class, 'store'])->name('counsellor.pricings.store')->middleware('throttle:30,1,counsellor.pricings.store');
    Route::delete('/counsellor/{counsellorId}/pricings', [CounsellorPricingController::class, 'destroy'])->name('counsellor.pricings.destroy')->middleware('throttle:30,1,counsellor.pricings.destroy');
    // TT-7.11d1/SCRUM-473: a counsellor withdrawing their featuring consent, or opting back in (their own only).
    Route::post('/counsellor/recognitions/{recognition}/consent', CounsellorRecognitionConsentController::class)->name('counsellor.recognitions.consent')->whereNumber('recognition')->middleware('throttle:10,1,counsellor.recognitions.consent');
    // TT-7.6d/SCRUM-228: deliberately no {counsellorId} route param -- self-service only, always
    // the authenticated user's own counsellor/payout (security requirement carried from TT-7.6a's
    // review). TT-7.6e's admin-on-behalf-of trigger reuses this same route via counsellorId in
    // the request body instead, which GetPayoutTargetCounsellorAction only honors for an admin.
    Route::post('/payout-destination', [PayoutController::class, 'onboardDestination'])->name('payout.destination.store')->middleware('throttle:30,1,payout.destination.store');
    // A tighter ceiling than the form-submission rate above -- this one actually moves money
    // (security-engineer finding; TriggerCounsellorPayoutAction's own locked transaction already
    // prevents a double-spend, this is just a lower ceiling on attempts).
    Route::post('/payout/trigger', [PayoutController::class, 'triggerPayout'])->name('payout.trigger')->middleware('throttle:6,1,payout.trigger');
    Route::post('/counsellor/{counsellorId}/verify', [CounsellorController::class, 'verifyCounsellor'])->name('counsellor.verify');
    Route::post('/counsellor/{counsellorId}/verify-email', [CounsellorController::class, 'sendVerificationEmail'])->name('counsellor.email.verification');
    // SCRUM-134: was missing entirely -- the frontend's delete button has always called this
    // route name, it just never existed.
    Route::delete('/counsellor/{counsellorId}', [CounsellorController::class, 'deleteCounsellor'])->name('counsellor.delete');

    Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
    // SCRUM-50: what we hold about the signed-in person -- their own only, so no user in the route.
    Route::get('/profile/your-data', YourDataController::class)->name('profile.your-data')->middleware('throttle:30,1,profile.your-data');
    // SCRUM-432: a copy of it -- password (and two-factor code) each time; 3 an hour.
    Route::post('/profile/your-data/download', YourDataDownloadController::class)->name('profile.your-data.download')->middleware('throttle:3,60,profile.your-data.download');
    // SCRUM-530: "Your payments" -- the signed-in person's own only, so no user in the route.
    Route::get('/payments', [PaymentHistoryController::class, 'index'])->name('payments')->middleware('throttle:60,1,payments');
    // SCRUM-531: a PDF receipt for one of the signed-in person's own successful payments -- anyone else's, or one with
    // no receipt, is a 404 (GetPaymentReceiptAction decides).
    Route::get('/payments/{transaction}/receipt', PaymentReceiptController::class)->name('payments.receipt')->where('transaction', '[0-9]{1,18}')->middleware('throttle:10,1,payments.receipt');
    // SCRUM-534: a guardian's read-only view of a minor ward's payments (GetUserTransactionHistoryAction decides; any
    // refusal is a 404).
    Route::get('/guardian/wards/{ward}/payments', [PaymentHistoryController::class, 'ward'])->name('guardian.wards.payments')->whereNumber('ward')->middleware('throttle:60,1,guardian.wards.payments');
    // SCRUM-622 (SCRUM-593 M4): what a guardian can pay for on their minor ward's behalf (the Guardian Hub's pay cards) --
    // anyone but one of the ward's guardians that count, while the ward is a minor, gets a 404 (ShowWardPayablesRequest).
    Route::get('/guardian/wards/{ward}/payables', WardPayablesController::class)->name('guardian.wards.payables')->whereNumber('ward')->middleware('throttle:60,1,guardian.wards.payables');
    // SCRUM-524: the guardian hub (approvals, wards' therapies, guardianships) and a client's own upcoming sessions --
    // the signed-in person's own only, so no user in either route.
    Route::get('/guardian/wards', GuardianHubController::class)->name('guardian.wards')->middleware('throttle:60,1,guardian.wards');
    Route::get('/my-sessions', MySessionsController::class)->name('sessions.mine')->middleware('throttle:60,1,sessions.mine');
    // SCRUM-36: the private journal -- the signed-in person's own only (no user in any route).
    Route::get('/profile/journal', [JournalController::class, 'index'])->name('profile.journal')->middleware('throttle:60,1,profile.journal');
    Route::get('/profile/journal/entries', [JournalController::class, 'entries'])->name('profile.journal.entries')->middleware('throttle:60,1,profile.journal.entries');
    // SCRUM-440: the journal as day notes, and searching it (a POST: the term never lands in a URL or a log).
    Route::get('/profile/journal/days', [JournalController::class, 'days'])->name('profile.journal.days')->middleware('throttle:60,1,profile.journal.days');
    Route::post('/profile/journal/search', [JournalController::class, 'search'])->name('profile.journal.search')->middleware('throttle:10,1,profile.journal.search');
    Route::post('/profile/journal', [JournalController::class, 'store'])->name('profile.journal.store')->middleware('throttle:20,1,profile.journal.store');
    Route::patch('/profile/journal/{entry}', [JournalController::class, 'update'])->whereNumber('entry')->name('profile.journal.update')->middleware('throttle:30,1,profile.journal.update');
    Route::delete('/profile/journal/{entry}', [JournalController::class, 'destroy'])->whereNumber('entry')->name('profile.journal.destroy')->middleware('throttle:30,1,profile.journal.destroy');
    Route::delete('/profile/journal', [JournalController::class, 'destroyAll'])->name('profile.journal.destroy-all')->middleware('throttle:5,1,profile.journal.destroy-all');
    // SCRUM-38: the journal as a PDF -- password (and two-factor code) each time; 3 an hour.
    Route::post('/profile/journal/export', JournalExportController::class)->name('profile.journal.export')->middleware('throttle:3,60,profile.journal.export');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update')->middleware('throttle:10,1,profile.update'); // SCRUM-422: it checks the password when the email changes
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy')->middleware('throttle:6,1,profile.destroy'); // SCRUM-422: checks the password
    // Self-service only -- always operates on $request->user(), never a route-supplied user id,
    // so there's no other-user id to check/enumerate (SCRUM-182/TT-10.6).
    Route::post('/profile/avatar', [ProfileController::class, 'updateAvatar'])->name('profile.avatar.update')->middleware('throttle:10,1,image-uploads'); // SCRUM-192: image uploads, own counter
});

require __DIR__.'/auth.php';

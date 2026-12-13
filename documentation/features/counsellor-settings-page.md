# Counsellor settings page, separate from the public profile (SCRUM-522, UI-13)

The counsellor profile page (`/counsellor/{id}`) used to be one long scroll that mixed what visitors see with the
counsellor's private controls: the edit buttons, verification, payouts and account deletion. Now it is two pages:

- **`/counsellor/{id}`: the public profile.** Visitors see the same profile as before. Its counsellor sees that same
  profile, plus an **Edit** button at the top right that opens their settings.
- **`/counsellor/{id}/settings`: "Counsellor settings".** Only the counsellor who owns it can open it. It has four
  sections, each with an anchor:
  - **Profile and pricing** (`#profile`). One row for each part of the public profile: photos; name, about and
    profession; pricing; contact; preferences. Each row has an Edit button that opens the same dialog as before
    (preferences use the PreferencePicker from SCRUM-508 wave 2). "Request email verification" is on the contact row.
  - **Verification** (`#verification`). The steps to certification, the verification status card with its verify
    action, and the verification request form.
  - **Payouts** (`#payouts`). The payout destination, the available balance and the earnings that make it up,
    Withdraw, and the payout history. **Withdraw** now opens a confirmation (ConfirmDialog through `useConfirm`) that
    shows the amount and the destination before anything is sent. If the payout is refused, the reason shows in the
    dialog.
  - **Account** (`#account`). Delete the counsellor account. You have to enter your password in the confirmation, as
    before.

## Where it is linked from

- **Account menu** (desktop dropdown and phone menu): "Counsellor Settings", for any signed-in counsellor. It is
  hidden while you are on the settings page.
- **Counsellor dashboard** (`/counsellor/dashboard`): "Settings" beside the page title. The Earnings card's
  "Payouts" link goes to `#payouts`. The verification card's verify action opens the settings page with the form
  already open.
- **The public profile**: the owner's Edit button.

## Verify links in emails

The three verification emails (ending soon, ended, revoked) now link to
`/counsellor/{id}/settings?verify=1#verification`. That opens the verify form if the counsellor may ask for
verification now.

Emails sent before this change link to `/counsellor/{id}?verify=1`. Those links still work:
`CounsellorController::show` redirects them to the new address when the visitor is the counsellor, or is signed out.
A signed-out visitor goes through sign-in and then lands on the settings page. Any other signed-in person just sees
the public profile.

## Authorization

`GetOwnCounsellorForSettingsAction` decides access:

- A guest is redirected to sign in (the route uses the `auth` middleware).
- Any other user, another counsellor or an administrator gets **403**.
- A counsellor id that doesn't exist gets **404**. A non-numeric id also gets 404, because it doesn't match the route.

Payout data (`payoutOverview`) is now only sent to the settings page. The public profile doesn't send it, even to
its owner.

## What was built

| Piece | Where |
| --- | --- |
| Route `counsellor.settings` (`GET /counsellor/{counsellorId}/settings`, auth, numeric id) | `routes/web.php` |
| `CounsellorController::settings`, and the `?verify` redirect in `show` | `app/Http/Controllers/CounsellorController.php` |
| `CounsellorService::getCounsellorSettingsData()` (`getCounsellorData()` now returns only the profile's recognitions) | `app/Services/CounsellorService.php` |
| `GetOwnCounsellorForSettingsAction` | `app/Actions/Counsellor/` |
| Mail links | `app/Notifications/CounsellorVerification{Ending,Ended,Revoked}Notification.php` |
| Settings page | `resources/js/Pages/Profile/Counsellor/Settings.vue` (replaces the empty `Edit.vue`, which was deleted) |
| Sections | `resources/js/Pages/Profile/Counsellor/Partials/`: `CounsellorProfileSettingsSection`, `CounsellorVerificationSection`, `CounsellorVerifyModal`, `CounsellorPayoutsSection`, `CounsellorDeleteSection` |
| Public profile | `Show.vue` (now about 330 lines, down from 1,166), with `Partials/CounsellorPreferencesCard` and `Partials/CounsellorActivitiesCard` split out |
| Payout rules (pure JS) | `resources/js/Support/counsellorPayouts.js`, tested in `tests/js/counsellorPayouts.test.mjs` |
| Strings | `lang/en/counsellors.php` (`settings.*`), `lang/en/layout.php` (`nav.counsellor_settings`) |
| Tests | `tests/Feature/CounsellorSettingsPageTest.php` |

## Test data

Every account's password is `password`. See `documentation/seeded-data.md`.

| Account | Use it for |
| --- | --- |
| `payout_demo_counsellor` | Payouts: GHS 135.00 waiting and no destination. Add a destination, then press Withdraw and check the dialog shows **GHS 135.00** and the destination. A real withdrawal needs a Paystack key. |
| `unverified_counsellor` | Verification: the "request verification" action, and `?verify=1`. |
| `deletable_counsellor` | Account: deleting the account succeeds. |
| `sarah_johnson` | A verified counsellor: the public profile with the Edit button, and the other forbidden cases (open another counsellor's `/counsellor/{id}/settings` and you get 403). |
| `maria_garcia` | A non-counsellor: the 403 on a counsellor's settings page, and the unchanged public profile. |

## How to try it

1. Sign in as `payout_demo_counsellor`. Open the account menu and choose **Counsellor Settings**. You should see the
   four sections.
2. In **Payouts**, choose Edit and add a mobile-money destination. Then press **Withdraw**. The dialog shows the amount
   (GHS 135.00) and the destination ("Mobile Money · ****… (GHS)"). Press Cancel and nothing is sent.
3. Open `/counsellor/dashboard`. "Settings" and "Payouts" both go to the settings page, and "Payouts" lands on
   `#payouts`.
4. Open your public profile (`/counsellor/{id}`). It has an **Edit** button and no payouts, verification controls or
   delete button.
5. Sign in as `unverified_counsellor` and open `/counsellor/{id}?verify=1`. You are redirected to
   `/counsellor/{id}/settings?verify=1#verification` and the verify form opens.
6. Sign in as `maria_garcia` and open any counsellor's `/counsellor/{id}/settings`. You get 403. Their
   `/counsellor/{id}` shows the same public profile as before.

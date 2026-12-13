# Become-a-counsellor steps and status chips (SCRUM-523, UI-14)

## What was built

- The "become a counsellor" steps list (`resources/js/Components/CounsellorCreationSteps.vue`) shows each step's
  explanation under its name all the time. It used to appear only on a double-click, which phones and keyboards
  can't do.
- Step labels use text colours that pass WCAG AA on white (green-800 for steps already reached, gray-700 for the
  rest). Reached steps are also announced to screen readers ("reached"), and the current step has
  `aria-current="step"`.
- The Verified / Certified chips next to the navigation (`BecomeCounsellorButton.vue`) and the account-status chip on
  a counsellor profile no longer hide the mouse pointer, and their text contrast passes AA.

## Where the steps appear

- **Profile page** (`/profile`), "Become a counsellor" section, for a user who isn't a counsellor yet.
- **Become a counsellor dialog** (the "become counsellor" button in the navigation), above the form.
- **Counsellor profile** (`/counsellor/{id}`), "Account status" card (the owner sees the four steps with
  explanations; a visitor sees the four status names), and the "Request verification" dialog.

## Test data

- `unverified_counsellor` / `password` (see `documentation/seeded-data.md`) -- a counsellor at step 1. Open their
  counsellor profile from the navigation ("verify" link): the account-status chip reads "Registered" with the pointer
  still visible; the "Account status" card lists four steps, each with its explanation, step 1 green. Open
  "request verification": the steps show at the top, step 2 reached.
- A new user (register at `/register`) -- open `/profile`: the "Become a counsellor" section shows all four steps with
  their explanations and none reached; click "become counsellor" in the navigation to see the same list in the dialog.
- A verified or certified counsellor (any seeded verified counsellor in `documentation/seeded-data.md`) -- the
  navigation chip "verified"/"certified" keeps the normal pointer on hover.

## Expected result at 390px

Every explanation is readable without any tap; the step text wraps rather than overflowing; nothing needs a
double-click.

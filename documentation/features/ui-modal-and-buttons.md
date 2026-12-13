# One Modal, button variants and accessible alerts (SCRUM-510, SCRUM-512)

A UI consistency pass. Every dialog is now the same component, with a visible title, a close button, and one
scroll area that fits a phone. Buttons come in four variants with a built-in disabled and busy state. Alerts are
announced by screen readers. The nav's Requests item shows how many requests are waiting on you.

## Component APIs

### `Modal.vue`
- **Props:**
  - `show`
  - `size`:
    - `sm`: confirmations; a card on phones, `sm:max-w-md`
    - `md`: `sm:max-w-lg`
    - `lg`: the default, `sm:max-w-2xl`
    - `xl`: `sm:max-w-4xl`
    - Everything except `sm` fills the screen on phones.
  - `title`: an `h2`, and the dialog's accessible name
  - `closeable`: default true. Set it false to block Escape, backdrop and X.
  - `closeButton`: default true. Shows the header X.
  - `padded`: adds body padding.
- **Slots:**
  - `#title`: custom heading content, e.g. `<LocalizedText>` or a focusable span.
  - default: the body. It is the only part that scrolls.
  - `#footer`: stays fixed under the body. A submit button there needs `form="<form id>"`.
- **Event:** `close`.
- **Behaviour:**
  - Focus is trapped while open and returns to the opener on close.
  - The first field gets focus, not the X; an `autofocus` element wins.
  - Escape only closes the dialog on top.
  - In dev, a dialog opened with no title logs a `console.warn`.
- **`MiniModal.vue`:** an alias, `<Modal size="sm" padded>`, that passes every prop and slot through.

### Buttons: `PrimaryButton`, `SecondaryButton`, `DangerButton`, `WarningButton` (all on `BaseButton.vue`)
- **Props:**
  - `disabled`: greyed out, with a not-allowed cursor.
  - `busy` or `processing`: disabled, `aria-busy`, a spinner; it keeps its colour.
  - `type`: Secondary defaults to `button`; the others use the browser default (`submit` inside a form).
- **Sizing:** every button is at least 44px tall.
- **Rule:** pass layout classes only, never colours. Choose the variant instead, e.g.
  `<component :is="retry ? WarningButton : PrimaryButton">`. Cancel goes on Secondary.

### `Alert.vue` (same props and events as before)
- Success and info alerts use `role="status"` and hide after `time`.
- Errors use `role="alert"` and stay until their close button (named "Close") is used.
- All alerts stack under the nav, so lingering errors don't overlap.
- They stay reachable by keyboard while a dialog is open.

### Also
- `FormLoader` and `HelpButton` text meet 4.5:1 contrast.
- `HelpButton` and the nav's Requests are real buttons.
- The Requests dialog's status tabs are a tablist: arrows, Home and End move between them.

## How to try it

1. Run `docker compose up -d`, then open http://localhost:8000.
2. Log in as `org_demo_member_invitee` / `password`. The username in the nav has a red dot. Open the dropdown:
   "Requests" shows a count of 1.
   - On a phone-sized window, the hamburger has the dot and the mobile menu's Requests item has the count.
3. Open Requests. Tab to the status tabs and use the arrow keys. Accept the invitation; when the dialog closes, the
   count goes away.
4. Open "Create therapy" → Individual at 360px wide. Check that:
   - the dialog fills the screen with the title fixed at the top;
   - only the form scrolls;
   - the X closes it and focus returns to the button that opened it.
5. Cause an error, e.g. submit a form with a field left invalid that the server rejects. The red alert stays until
   you press its close button, and Tab reaches that button even with a dialog open.
6. Log in as the super admin (`mr_robertamoah`). The Requests count includes `dobchange_demo_no_guardian`'s
   date-of-birth change and `age_verification_demo_user`'s age verification.

## Test data

- `org_demo_member_invitee`: one pending organisation invitation, waiting on them.
- `dobchange_demo_first_guardian`: counts the ward's date-of-birth change while the guardianship lasts.
  `dobchange_demo_multi_guardian` is the ward.
- `mr_robertamoah` (super admin): the admin queue's no-guardian dob change, age verification and safeguarding
  exception (`paused_minor_demo_counsellor`'s request).

See `documentation/seeded-data.md` for every seeded account.

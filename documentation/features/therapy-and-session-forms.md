# Therapy and session forms: field fixes, one form per entity (SCRUM-517, UI-8)

## What was built

**Field fixes (first commit).**
- In all four therapy forms (create and edit, individual and group), the Payment Type field showed the session
  type's error. It now shows the `paymentType` error.
- On create, a server validation error never showed under its field at all. A Laravel 422 has a `message` as well as
  `errors`, and the form checked `message` first. Field errors are now checked first, with a short "There has been a
  validation error" alert.
- Labels point at their inputs:
  - "Background Story" and "About" pointed at an `id="story"` that no field had.
  - The currency select has its own "Currency" label.
  - The counsellor search and session search inputs are labelled.
  - The hidden image input on the post form is labelled.
- Form text can be selected and copied again (the forms were `select-none`).

**One form per entity (second commit).** Each create/edit pair is now one component with a `mode` prop
(`'create'` | `'edit'`). Every form keeps its state in Inertia's `useForm()`, so server field errors land in
`form.errors.<field>` either way. The old twins are deleted.

| Entity | Component | Create submits to | Edit submits to |
|---|---|---|---|
| Individual therapy | `IndividualTherapyFormModal.vue` | `api.therapies.create` (axios) | `therapies.update` (Inertia patch) |
| Group therapy | `GroupTherapyFormModal.vue` | `group.therapies.create` (axios) | `group.therapies.update` (Inertia patch) |
| Session | `SessionFormModal.vue` | `sessions.create` / `group.sessions.create` (Inertia post) | `api.sessions.update` (axios) |
| Discussion | `DiscussionFormModal.vue` | `api.discussions.create` (axios) | `api.discussions.update` (axios) |
| Topic | `TopicFormModal.vue` | `api.topics.create` (axios) | `api.topics.update` (axios) |
| Post | `PostFormModal.vue` | nothing: emits the post to Home | nothing: emits it to PostComponent |

The endpoints did not change.
- **axios submits:** `Support/formSubmit.js` `sendForm(form, request)` behaves like `form.post()`. The form is busy
  while the request runs, old errors are cleared, and a 422's field errors are set on the form.
- **Shared therapy rules** live in `Support/therapyForm.js`:
  - `therapyFormError()` holds the client-side checks that create and edit share. It replaces
    `Composables/useTherapyFormValidation.js` and the copy that was inline in each create form.
  - `lockedAfterFirstSession()` decides what an edit hides once a session has been held.
- **Footer buttons:** each form's submit button moved into the Modal footer (`form="<id>"`), next to a Cancel button.
  They stay visible at the bottom of a phone screen.

**What stays the same.**
- **Locks.** Once a session has been held, an edit still hides the session type, the maximum sessions and the
  payment details (per, currency, amount, in-person amount). The Payment Type select still shows, and the server
  refuses changing it (`EnsureTherapyDataIsValidAction`).
- **Create-only fields.**
  - Individual: `strictPaymentGate`.
  - Group: `strictPaymentGate`, `allowFreeHistoricalAccess`, and the earnings-share fields.
  - An edit never sends the payment-gate fields. They have their own routes and authorization.
- **Events.**
  - Therapy forms: `successful` and `closeModal`, unchanged.
  - Session, discussion, topic and post forms: now `saved` (the saved record) and `close`. Each caller does exactly
    what it did with the old `onSuccess`/`onUpdate`/`created`/`updated`/`closeModal` events.
- **Alerts.** Every success and refusal message is the same as before.

## Test data

Every account's password is `password` (see `documentation/seeded-data.md`).

| What | Account | Record |
|---|---|---|
| Create an individual or group therapy | `maria_garcia` | the "Create Therapy" button in the nav |
| Edit an individual therapy | `status_bar_client` (its creator) | "Status Bar Demo Therapy" (Therapy 78) |
| Edit a group therapy | `status_bar_counsellor` (its creator) | "Status Bar Demo Group" (group therapy 30) |
| Edit a therapy where the locks show | `maria_garcia` / the client of any seeded sample therapy with a held session | the seeded sample therapies |
| Create a session or a discussion | `sarah_johnson` | "Chat Demo Individual Therapy" (therapy page) |
| Edit a session | `michael_chen` | "In-Person Demo Session" in "In-Person Demo Therapy" |
| Edit a discussion | `sarah_johnson` | "Editable Demo Discussion" |
| Create or edit a topic | `sarah_johnson` | "Chat Demo Individual Therapy", chat page (`/therapies/{id}/chat`), "create topic" |
| Create or edit a post | `sarah_johnson` | Home page |

No new seed data was needed.

## How to try it (390px and 1280px)

For each form, open it, trigger one server validation error, and check that the message appears **under that field**
with a red "validation error" alert. Then submit it properly and check the success alert and the result. In every
form:
- clicking a label focuses its field;
- text can be selected;
- Cancel and the submit button stay in the footer.

1. **Create individual therapy** (`maria_garcia`). Click "Create Therapy", then "Individual".
   - Fill in Name, Session type ONCE and Payment type FREE, and leave Background Story empty. Click create.
   - Expected: "The background story field is required." under Background Story.
   - To see a Payment Type error, use devtools to change the Payment Type option's value to `BARTER`, then submit.
     Expected: "The selected payment type is invalid." under **Payment Type** (not under Session Type).
2. **Create group therapy** (`maria_garcia`). Click "Create Therapy", then "Group".
   - Leave About empty. Expected: "The about field is required." under About.
   - The same devtools step gives the Payment Type error under Payment Type.
   - PAID + Session + in-person now shows the In-person Amount field. The server requires it, and the old form had
     no field for it.
3. **Edit individual therapy** (`status_bar_client`). Open "Status Bar Demo Therapy", then More, then Update.
   - Paste more than 255 characters into Name. Expected: "The name field must not be greater than 255
     characters." under Name.
   - Devtools `BARTER` on Payment Type. Expected: the invalid message under Payment Type.
4. **Edit group therapy** (`status_bar_counsellor`). Open "Status Bar Demo Group", then More, then Update. Do the
   same as step 3.
5. **Locks.** Open the update form on a therapy with at least one HELD session.
   - Expected: the note "You cannot make changes to payment type and amounts..." shows.
   - Session Type, Maximum Sessions, Amount Per, Currency and Amount are hidden.
   - Payment Type still shows. Changing it is refused with the server's alert.
6. **Create session** (`sarah_johnson`, therapy page, "create session"). Leave About empty.
   - Expected: "The about field is required." under About.
   - The alert names the fields, as before.
7. **Edit session** (`michael_chen`, "In-Person Demo Therapy"). On "In-Person Demo Session", choose "show actions",
   then update.
   - A Name over 255 characters gives the error under Name.
   - A one-character landmark gives the error under the place picker.
8. **Create discussion** (`sarah_johnson`, therapy page, "create discussion"). Leave Description empty.
   - Expected: "The description field is required." under Description.
9. **Edit discussion** (`sarah_johnson`, "Editable Demo Discussion", update).
   - The update endpoint has no field validation. An empty Name is stopped by the browser's required prompt.
   - Clicking the current session marks it removed (red). Clicking it again restores it.
10. **Create topic** (`sarah_johnson`, the therapy's chat page, "create topic").
    - Name filled and Description empty: the "Name and description are required" alert.
    - A Name over 255 characters: the error under Name.
11. **Edit topic** (on a topic badge, choose "show actions", then update). A Name over 255 characters gives the error
    under Name.
12. **Create and edit post** (Home).
    - Submitting with no content and no image shows "add a content" and "add a file" under the two fields.
    - On edit, removing a saved image moves it to "deleted images". Clicking it there restores it.

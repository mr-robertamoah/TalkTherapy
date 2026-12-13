# Chat page: full height on phones, one accessible message box (SCRUM-516, UI-7)

## What was built

- **One message box** for every chat: `resources/js/Components/ChatComposer.vue`, used by the 1:1 and group therapy
  chat (`TherapyComponent.vue`, through `Pages/TherapyChat.vue`) and the discussion chat (`Pages/Discussion/Chat.vue`).
  It replaces the two copy-pasted composers. It only presents: the message, its files and the upload pipeline stay in
  each page's `useMessage()` (unchanged), and the composer talks to it through props and events (`send`,
  `cancel-reply`, `cancel-edit`, `remove-file`, `attach`). The hidden file input and `MediaCapture` stay in the pages.
  - A labelled textarea (visually hidden label "Message", placeholder "Write a message", and a short hint under the box
    tied with `aria-describedby`: "Enter to send · Shift+Enter for a new line", or for the other setting "Enter for a
    new line · Ctrl+Enter to send" (Cmd on Apple devices). The hint shows in small grey text from `sm` (640px) up; on
    phones it is for screen readers only). It grows with its text up to about five lines
    (where the browser supports `field-sizing`).
  - **Enter sends, Shift+Enter (or Alt+Enter) starts a new line**, never while an input method is composing
    (`isComposing`, or Safari's `keyCode 229`). Enter in an empty box does nothing. **Escape** cancels an edit or a reply.
    Ctrl+Enter / Cmd+Enter sends too. The decision is the pure `resources/js/Support/chatComposer.js`
    (`composerKeyAction`, with its `enterSends` option; `shouldSendOnKeydown`; `enterSendsFor`), with Node tests in
    `tests/js/chatComposer.test.mjs`.
  - **The Enter key is a per-user setting** (follow-up, product owner's decision): Preferences (`/preferences`) has a
    **Chat** section with two radio options -- "Enter sends, Shift+Enter adds a new line" (the default, and what
    everyone who never chose gets) and "Enter adds a new line" (then the Send button, or Ctrl/Cmd+Enter, sends). It is
    saved with the other preferences (same button, same "You have unsaved changes." note) into
    `users.settings.chat_enter` (`send` | `newline`; `POST /preferences` field `chatEnter`, validated against
    `App\Enums\ChatEnterKeyEnum`, anything else is a 422-style validation error). Saving it never touches the other
    settings (anonymous, cases, languages, religions). The composer reads it from the shared
    `auth.user.settings.chat_enter`; the Preferences page from its `chatEnter` prop (`send` when missing or unknown).
    In either mode, an empty box ignores Enter, and Enter never sends while an input method is composing. There is no
    toggle in the composer itself.
  - **Send** ("Send message") and **Attach** ("Attach a photo, picture or voice note") are real `<button>`s. Send is
    always there, disabled while there is nothing to send. Attach opens a small dialog (the shared `Modal`) with three
    buttons: "Take a photo", "Record a voice note", "Choose a picture" -- the same camera / microphone / file paths as
    before (`useMessage().clickedIcon`).
  - The reply being written shows above the box with a **Cancel reply** button; editing shows "Editing your message"
    with a **Cancel editing** button.
  - Focus goes back to the box after sending, cancelling, or choosing a reply or an edit.
  - When the person can't write (not a participant, therapy paused, session not online or not started) the bar stays,
    with "You can't send messages here right now." While the first page of messages loads it is just the bar.
- **Messages' actions by keyboard**: each message the person may act on has a small "Message options" (⋯) button that
  opens its existing actions dialog (reply, update, delete...). Double-clicking a message still works. (The delete
  logic itself is untouched.)
- **Full height**: with a session going, the therapy chat page (and always the discussion chat page) is exactly the
  screen's height (`AuthenticatedLayout`'s new `fill` prop: `100dvh`, no footer, a slimmer header): header, session
  status bar, then the message list -- the one thing that scrolls -- then the message box at the bottom. Without a
  session going, the therapy chat page is still the sessions-and-topics browser as before (a normal page). The
  "load older messages" (⋯), "go to the newest messages" (▼) and "show more" controls are buttons now too.
- **"I need help now" never covers the chat**: on these pages it is part of the message bar
  (`Components/HelpNow/HelpNowInlineButton.vue`, at the start of the bar: a round red button on phones and tablets,
  the full pill from `lg`). While one is on the page, the floating button from `HelpNowRoot` is hidden
  (`useHelpNow().inlineButtons`); both open the same dialog.

## How to try it

Everything uses password `password`. Seeded data: see `documentation/seeded-data.md`.

### Test data

- 1:1 (anonymous) therapy: **"Status Bar Demo Therapy"** -- counsellor `status_bar_counsellor`, client
  `status_bar_client`. Chat: `/therapies/<id>/chat` (id 78 on the current dev database).
- Group: **"Status Bar Demo Group"** -- `status_bar_counsellor` (creator and counsellor), members `status_bar_ama`,
  `status_bar_kofi`, `status_bar_anon`. Chat: `/group-therapies/<id>/chat` (id 30 on the current dev database).
- Discussion: **"Chat Demo Discussion"** -- `sarah_johnson` and `michael_chen`. Chat: `/discussions/<id>/chat`.
- The live sessions last an hour after seeding. Top them up with
  `docker compose exec -u www-data php php artisan db:seed --class=SessionStatusBarDemoSeeder` (Status Bar ones) and
  `docker compose exec php php artisan demo:refresh-chat` (Chat Demo ones).

### Steps (at 390px wide, then 1280px)

1. Sign in as `status_bar_counsellor` and open the Status Bar Demo Therapy's chat. The page does not scroll: header,
   status bar, messages, and the message box pinned at the bottom with the red help button at its left. Only the
   message list scrolls. The floating help button is gone.
2. Type a message and press **Enter** -- it sends, and the cursor stays in the box. **Shift+Enter** adds a new line.
   Enter in an empty box does nothing.
3. Tab to a message's **Message options** button, press Enter, choose "reply to message": the reply shows above the box
   and focus is in the box. Tab to **Cancel reply** (or press Escape) -- it goes away.
4. Choose "update" on your own message: "Editing your message" shows; Enter saves the change; **Cancel editing** (or
   Escape) discards it.
5. Tab to **Attach**, press Enter: a dialog with three buttons. "Choose a picture" opens the file picker; "Take a photo"
   and "Record a voice note" open the camera / recorder as before. The chosen file shows above the box; send it.
6. In a second browser, sign in as `status_bar_client` and open the same chat: messages arrive both ways; the client
   still shows as the masked anonymous name.
7. Repeat 1--5 in the group chat (`status_bar_ama` and `status_bar_kofi`) and the discussion chat (`sarah_johnson` and
   `michael_chen`).
8. Enter setting: open `/preferences` as `status_bar_counsellor`, choose **Enter adds a new line** in the Chat section
   ("You have unsaved changes." appears), click **set preferences**. Back in the chat, the hint under the box (1280px)
   reads "Enter for a new line · Ctrl+Enter to send" (Cmd on a Mac); **Enter** now adds a new line, **Ctrl+Enter** (or
   the Send button) sends. Switch back to the first option and Enter sends again. The Anonymity checkbox and the
   chosen cases/languages/religions are unchanged by either save.
9. Click the red help button: the "I need help now" dialog opens. Open any other page: the floating button is back.

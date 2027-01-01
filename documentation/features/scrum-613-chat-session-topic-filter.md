# SCRUM-613: chat session picker and topic filter

## What changed

On a therapy's chat page (`/therapies/{id}/chat`, `/group-therapies/{id}/chat`):

- **No session running:** the chat opens straight on the most recent session that has messages. A "Session"
  drop-down (one tap, or the keyboard) lists every session as "date · status · name", those with messages first
  ("With messages" / "No messages"), with "More sessions" while there are more. The old Sessions/Topics checkboxes and
  the sideways cards that needed a double-tap are gone. With no session that has messages, the chat says so.
- **Topics as labels:** a message about a topic shows the topic's name as a small label above its text.
- **Topic filter:** when a message in view has a topic, a "Topic" drop-down appears ("All topics" + each topic in view).
  Choosing one shows that topic's messages from every session, with a line "Showing messages about "…" from every
  session." and a "Show all messages" button. Sending a message while filtered goes back to the session first.
- **Counsellor topics (1:1 only):** a "Topics" button (the current topic beside it while a session runs) opens one list:
  "New topic", "End current topic", and for each topic "Set as current" (while a session runs) and "View messages". No
  double-taps.
- **Fixed:** sending a message after "Set as current" threw an error and left the text in the box; it now sends and the
  box clears.
- **Server:** the session list (`GET /api/therapies/{id}/sessions`) sends `hasMessages` per session the viewer may read,
  lists sessions with messages first with `?messagesFirst=1`, and lists a group's sessions with `?groupTherapyId=`.
  Access is unchanged: a session kept back by the payment gate never says whether it has messages, and never sorts ahead.

## Test data

Passwords are `password` (see `documentation/seeded-data.md`).

- **Session picker and topic filter:** log in as `maria_garcia` (or `sarah_johnson`) and open the chat of
  **Chat Filter Demo Therapy** (`ChatFilterDemoSeeder`).
- **Setting a topic while chatting:** log in as `sarah_johnson` and open the chat of **Chat Demo Individual Therapy**
  (its live session; run `docker compose exec php php artisan demo:refresh-chat` if its hour has passed).

## How to try it

1. As `maria_garcia`, open Chat Filter Demo Therapy's chat at 390px wide. It shows "Chat Filter Demo: Second session"
   and its 6 messages straight away; three carry the label "Chat Filter Demo Topic: Sleep".
2. Open the Session drop-down: Second and First sessions are under "With messages"; the Missed and In-person sessions are
   under "No messages". Pick the In-person one: "This session is in person, so it has no chat messages."
3. Back on the Second session, choose "Chat Filter Demo Topic: Sleep" in the Topic drop-down: 5 messages from both
   sessions and the "Showing messages about…" line. "Show all messages" returns to the session.
4. As `sarah_johnson` on Chat Demo Individual Therapy's chat: tap **Topics** → **Set as current** on "Chat Demo Topic:
   Sleep". Send a message: no console error, the box clears, and the message carries the topic label. **Topics** →
   **End current topic** ends it.

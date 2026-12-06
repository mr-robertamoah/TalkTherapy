# Open to offers (SCRUM-346: SCRUM-499, SCRUM-500, SCRUM-501)

A client can let counsellors offer to help a **private individual therapy**. The therapy stays private: it never
shows on Home, `/public-therapies` or the guest feed. Counsellors who can take on new clients see it on their own
list, with only what the client chose to share, and can offer to help. The client accepts or declines the offer
in the usual way.

## What was built

### SCRUM-499 (TT-4.43a): groundwork
- A counsellor's own offer never opens a private therapy or group. Full access comes from an **invitation to
  them** (`Counsellor::hasPendingInvitationFor()`), which is the client's choice.
- An offer on a therapy or group that isn't public is masked for everyone except the client it was sent to. The
  client shows as anonymous, and `for` is cut down to `{id, name: null, public: false}` with `canViewFor: false`.
  The request badge has its own lines for these. Since SCRUM-501 they read as offers, for example "You have
  offered to help with a private therapy."
- A missing therapy or group page gets the same refusal as a private one.

### SCRUM-500 (TT-4.43b): the backend
- Columns `therapies.open_to_offers`, `offers_show_story` and `offers_closed_by_guardian_at`.
- **One rule:** `Therapy::acceptsOffers()` covers the therapy itself (public or open, not a help chat, no
  counsellor, not ended, not blocked by a guardian). `acceptsOffersFrom(Counsellor)` covers the counsellor (not the
  client's own account or one of the client's guardians, verified and not suspended) and requires a minor client to
  have an actual active guardian. `scopeOpenToOffersFor()` is the same rule in SQL.
- Only the client can turn either setting on. Turning on is refused for a help chat, an ended therapy and a minor
  without an active guardian.
- When a minor turns it on (or turns the story on while it is open), their active guardians are told
  (`TherapyOpenedToOffersGuardianNotification`).
- **The guardian's switch** (`PATCH /therapies/{id}/open-to-offers`) only turns things off.
  - **D6:** it sets a block. While the client is a minor, they can't turn offers or the story back on until the
    guardian lifts it (`DELETE /therapies/{id}/open-to-offers/guardian-block`). Lifting it turns nothing on.
  - **D7:** the block also stops offers on a public therapy, and stops the therapy being made public.
- Pending counsellor offers are closed automatically whenever the therapy stops taking them. Invitations are never
  closed.

### SCRUM-501 (TT-4.43c): the frontend, the counsellor's list and the preview
- **The client's forms** (create and edit an individual therapy) have two switches, shown only for a private therapy
  with no counsellor:
  - "Let counsellors offer to help".
  - "Show my background story to counsellors", which can only be turned on while the first switch is on.

  The help text says exactly what counsellors see. It warns that the therapy's name is shown, and tells a minor that
  their guardian will be told. The settings are sent only when they change. While the guardian's block is on, the
  form shows a calm message and won't let the client turn either switch on or tick "Share to public". The server
  refuses these anyway.
- **The counsellor's list** (`GetTherapiesOpenToOffersAction`, `GET /counsellor/open-to-offers`, named
  `counsellor.open_to_offers`):
  - It is `scopeOpenToOffersFor()`, ranked by the counsellor's profile: their cases, and their languages against
    the client's saved ones. It never ranks by religion.
  - It is paged (6 to a page) in a seeded order.
  - Card state and minor clients' guardian cover are loaded in batches, so a page costs the same number of queries
    however many rows it has.
  - Only a counsellor who can take on clients gets it. Anyone else gets the same 403 with one message.
  - On **My Dashboard** it is the "Open to offers" section under "Therapies you could help", with "Show more".
    Each card has "Offer to help" (or "Offer sent") and, always, "View details", which opens the preview.
- **The preview** (`TherapyOfferPreviewResource`, the `PREVIEW_OFFER` access mode):
  - Who gets it: a counsellor who may offer on a private therapy open to offers, or who has a pending offer on
    one that is still taking offers and isn't suspended. They see it on the therapy's page (`/therapies/{id}`) instead
    of a refusal. The JSON route `/api/therapies/{id}` never gives the preview, only the generic refusal.
  - What it includes: the name, the cases, the payment type and terms (never the client's strict-payment-gate
    setting), the session type, whether in-person sessions are allowed, the created date, the card state and the
    match mark. It includes the background story only when the client chose to show it.
  - What it never includes: who the client is, sessions, topics or recordings.
  - The page's one action is "Offer to help". The chat, the therapy's sessions, topics and messages stay refused.
  - A private therapy that isn't open, a blocked one or a missing one gets the same "You are not allowed to access
    this therapy."
- **The guardian's panel** appears on the therapy's page for an active guardian of a minor client, while the therapy
  is waiting for a counsellor. It shows the current settings, with these controls:
  - "Turn off offers", which also turns the story off.
  - "Stop showing the story".
  - "Allow again", which lifts the block.

All new text is in `lang/en/offers.php`.

## How to try it

All seeded accounts use the password `password`. Sign in at http://localhost:8000/login. If your database was seeded
before SCRUM-501, reseed a **separate** database. Never reseed your main dev database.

### Test data
- `discovery_demo_counsellor` is Dr. Discovery Helper: verified, with the seeded case that the open therapies share.
- `discovery_demo_client` owns:
  - "Discovery Demo Therapy (open to offers)", with its story shown.
  - "Discovery Demo Therapy (anonymous, open to offers)", with its story hidden.
  - "Discovery Demo Therapy (private, not open)".
- `discovery_demo_minor` (15) owns:
  - "Discovery Demo Minor Therapy (open to offers)".
  - "Discovery Demo Minor Therapy (offers off by guardian)", with the guardian's block on.
- `discovery_demo_guardian` is `discovery_demo_minor`'s active guardian.
- `discovery_demo_user` is a client with no part in any of these.

See `documentation/seeded-data.md` for the rest.

### 1. The counsellor's list and preview
1. Sign in as `discovery_demo_counsellor` and open http://localhost:8000/counsellor/dashboard.
2. Scroll to **Open to offers**. You should see:
   - First, the two "Discovery Demo Therapy … open to offers" cards, each with the green match mark.
   - Then "Discovery Demo Minor Therapy (open to offers)", without the mark.
   - Each card shows "Private" and its cases.
   - The anonymous one says the client chose not to share their background story.
   - The "(private, not open)" and "(offers off by guardian)" therapies are **not** listed.
3. Open http://localhost:8000/public-therapies and Home. None of these private therapies appear.
4. On a card, choose **View details**. The therapy page, `/therapies/{id}`, shows the preview:
   - "A private therapy open to offers", with the cases, session type, payment, in-person and created date.
   - The story, or the "chose not to share" line.
   - No client name, sessions, topics, chat or participant actions.
5. Choose **Offer to help** on the page (or on a card) and confirm. The page or card now shows "Offer sent", and the
   card still has "View details".
6. In **Requests**, your offer reads "You have offered to help with a private therapy." It has no therapy name and no
   "View therapy" link.
7. Try `/therapies/{id}` for "Discovery Demo Therapy (private, not open)", and for a made-up id. Both send you home
   with "You are not allowed to access this therapy."

### 2. The client's switches
1. Sign in as `discovery_demo_client`. Open "Discovery Demo Therapy (private, not open)" and choose **update**.
2. Under "Share to public" you should see the **Open to offers** box. "Show my background story" stays disabled until
   "Let counsellors offer to help" is ticked.
3. Tick both and save. As `discovery_demo_counsellor`, the therapy now appears on the dashboard list.
4. Back as the client, accept or decline the counsellor's offer from Requests as usual.
5. Tick "Share to public": the Open to offers box disappears, because a public therapy takes offers anyway.

### 3. A minor and their guardian
1. Sign in as `discovery_demo_minor` and edit "Discovery Demo Minor Therapy (offers off by guardian)". The box says
   your guardian has turned offers off. Both switches and "Share to public" are disabled.
2. Sign in as `discovery_demo_guardian` and open that therapy, from the ward's therapies or `/therapies/{id}`.
   **Offers from counsellors** says offers are turned off. Choose **Allow again**.
3. As the minor, tick "Let counsellors offer to help" and save. The guardian gets a notification in the bell (and an
   email in Mailpit, http://localhost:8027).
4. As the guardian, on "Discovery Demo Minor Therapy (open to offers)", choose **Turn off offers**. The counsellor's
   list no longer shows it, and any pending offer on it is closed. The minor can't turn it back on.

## Known limits and follow-ups
- **SCRUM-502 (fixed):** a guardian whose date of birth is corrected to a minor stops counting; their wards with no
  other guardian are now paused and their therapies closed to offers, as for any other guardian loss (decision log).
- The counsellor's request row for an offer on a private therapy has no "View therapy" link (`canViewFor: false`),
  even while the counsellor could still open the preview. The preview is reached from the dashboard list's
  "View details".
- The list is on the counsellor dashboard only. It has no full page of its own. "Show more" loads further pages
  in place.
- The client sees the settings in the edit form only. The therapy page has no "open to offers" badge.
- Guardians are told only when a minor turns offers (or the story) on, not when the client turns them off.

## Deployment notes
No migrations, env vars or config beyond SCRUM-500's. One new route, `GET /counsellor/open-to-offers` (auth,
`throttle:60,1`). Rebuild the frontend assets.

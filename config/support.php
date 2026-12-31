<?php

// SCRUM-560: the support inbox.
return [
    // SCRUM-579 (the user's decision, 2026-12-30): the one support address -- shown on the privacy page, named in
    // emails that say "contact TalkTherapy support", and (later milestones) the reply-to and alert fallback. Read
    // through App\Support\SupportEmail::address(), which falls back to the default from-address (mail.from.address)
    // when this is unset or isn't a valid address. Separate from safety.fallback_mailbox on purpose: that one
    // gets urgent safety alerts nobody else is there for, and may be a different (smaller) set of people.
    'email' => env('SUPPORT_EMAIL'),

    // SCRUM-581: "we received your message" emails a day to one guest address (anyone can type someone else's) -- more
    // are still stored, just not confirmed. Counted per lower-cased address (hashed), NotifyContactMessageReceivedAction.
    'guest_confirmations_per_day' => 3,

    // SCRUM-581 (security review): and to all such addresses together, a day. Over it the message is still stored, the
    // email skipped and a warning logged.
    'guest_confirmations_global_per_day' => 500,

    // SCRUM-584 (SCRUM-560 M6, the user's decision): a handled support message, with its history and replies, is deleted
    // this many days after it was handled (PruneContactMessagesAction, daily). An open one is never deleted. Under
    // PruneContactMessagesAction::MINIMUM_DAYS the run is refused (a mistyped value must never shorten the year).
    'message_retention_days' => env('CONTACT_MESSAGE_RETENTION_DAYS') ?: 365,
];

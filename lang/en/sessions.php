<?php

// SCRUM-525 (UI-16): a session's card (Components/SessionBadge.vue) and the one session form
// (Components/SessionFormModal.vue).
return [
    // SCRUM-604: session notifications to a member who may not read a gated paid session (App\Support\SessionNotice) --
    // no session or topic name, and never a claim that it took place.
    'notice' => [
        'name' => 'the paid session scheduled for :time',
        'a_paid_session' => 'a paid session',
        'no_time' => 'a time to be confirmed',
        'subject' => 'A paid session',
        'created' => 'A paid session was scheduled for :time in :therapy.',
        'updated' => 'A paid session in :therapy was changed. It is now scheduled for :time.',
        'deleted' => 'A paid session that was scheduled for :time in :therapy has been deleted.',
        'due' => 'A paid session in :therapy, scheduled for :time, is about to start.',
        'status_changed' => 'The status of a paid session scheduled for :time changed.',
        'failed' => 'A paid session scheduled for :time in :therapy did not go ahead.',
        // Session-join fixes: the session notices' button and words about getting into a session (open_therapy,
        // open_group_therapy and starts_soon also serve the discussion notices).
        'open_session' => 'Open the session',
        'open_therapy' => 'Open the therapy',
        'open_group_therapy' => 'Open the group therapy',
        'starts_soon' => 'It starts in less than 30 minutes.',
        'due_named' => '":name" in :therapy is about to start.',
        'confirm_start' => 'is waiting for you to confirm it has started. Open the session and confirm it has started.',
        'confirm_end' => 'is waiting for you to confirm it has ended. Open the session and confirm it has ended.',
        // The status pop-up: :text is one of the "This session ..." endings (has started., confirm_start...).
        'status_popup' => 'A session in :therapy :text',
    ],
    // SCRUM-592: refused by the server (EnsureSessionPaymentTypeCanChangeAction).
    'payment_type_locked' => 'Someone has paid (or started paying) for this session, so it can\'t be switched between paid and free.',
    // SCRUM-605: switching online/in-person would change what someone already paid (or is paying) for this session.
    'type_locked' => 'Someone has paid (or started paying) for this session, so it can\'t be switched between online and in person: that would change its price.',
    // A session's status, as its card's chip shows it.
    'status' => [
        'pending' => 'Pending',
        'in_session' => 'In session',
        'in_session_confirmation' => 'Waiting to start',
        'held' => 'Held',
        'held_confirmation' => 'Waiting to end',
        'failed' => 'Failed',
        'abandoned' => 'Abandoned',
    ],
    // SCRUM-606: a session's details dialog (Components/SessionModal.vue).
    'details' => [
        'about' => 'About',
        'details' => 'Details',
        'type' => 'Type',
        'online' => 'Online',
        'in_person' => 'In person',
        'payment' => 'Payment',
        'free' => 'Free',
        'paid' => 'Paid',
        'status' => 'Status',
        'cases' => 'Cases',
        'no_cases' => 'No cases added.',
        'topics' => 'Topics',
        'no_topics' => 'No topics added.',
        'location' => 'Location',
        'landmark' => 'Landmark: :landmark',
        'directions' => 'Open in Google Maps',
        'new_tab' => '(opens in a new tab)',
        'schedule' => 'Schedule',
        'starts' => 'Starts',
        'was_to_start' => 'Was to start',
        'started' => 'Started',
        'ends' => 'Ends',
        'was_to_end' => 'Was to end',
        'ended' => 'Ended',
        'created' => 'Created :time',
    ],
    'badge' => [
        'show_more' => 'Show more',
        'show_less' => 'Show less',
        'actions' => 'Actions',
        'details' => 'Details',
        'actions_title' => 'Session actions',
        'update' => 'Update',
        'delete' => 'Delete',
        'pending_only' => 'Only a pending session can be updated.',
        'in_session' => 'A session can’t be changed while it is going on.',
        'deleted' => 'Your session has been deleted.',
        // SCRUM-556: an administrator closing a session nobody else can (e.g. its counsellor was suspended mid-way).
        'admin_close' => [
            'help' => 'As an administrator, you can close this session. It is marked abandoned and is not billed.',
            'button' => 'Close session',
            'confirm_title' => 'Close this session?',
            'confirm_message' => 'The session is marked abandoned for everyone in it. It is not billed and earns no star.',
            'confirm' => 'Close session',
            'done' => 'The session has been closed.',
        ],
        'delete_confirm' => [
            'title' => 'Delete this session?',
            'message' => "The session is removed from this therapy for everyone in it. You can't undo this.",
            'confirm' => 'Delete session',
        ],
    ],
    'form' => [
        'create_title' => 'Create session',
        'edit_title' => 'Update session',
        'creating' => 'Creating the session',
        'updating' => 'Updating the session',
        'name' => 'Name',
        'name_required' => 'Give the session a name.',
        'about' => 'About',
        'about_help' => 'Tells the client what this session is about.',
        'type' => 'Type',
        'type_choose' => 'Choose a type',
        'online' => 'Online',
        'in_person' => 'In person',
        'payment_type' => 'Payment type',
        'payment_choose' => 'Choose a payment type',
        'free' => 'Free',
        'paid' => 'Paid',
        'payment_help' => 'A paid session has to be paid for before it can start.',
        // SCRUM-592: under the payment type, when a session of a public therapy is set to free.
        'free_public_warning' => 'This therapy is public, so once this session is free its messages and topics can be read by anyone signed in, not only its members.',
        'cases' => 'Cases',
        'cases_help' => "Choose the therapy's cases this session is about.",
        'topics' => 'Topics',
        'topics_help' => "Choose the therapy's topics this session covers.",
        'location' => 'Location',
        'times' => 'Start and end times',
        'start_time' => 'Start time',
        'end_time' => 'End time',
        // :minutes is a number.
        'duration' => 'Duration: :minutes minutes',
        'cancel' => 'Cancel',
        'create' => 'Create',
        'update' => 'Update',
        'created' => 'Your session has been created.',
        'updated' => 'Your session has been updated.',
        // :fields is the list of fields the server refused.
        'field_errors' => 'Please check these fields: :fields.',
        'validation' => 'There has been a validation error. Please check your form.',
    ],
    // SCRUM-558: what happened to a session's end that nobody confirmed (SessionEndOutcomeNotification). Never says the
    // session took place: only that its end was confirmed, or who will decide it.
    'end_outcome' => [
        'greeting' => 'Hello :name,',
        'action' => 'Open the therapy',
        'a_session' => 'A session',
        'reminder' => [
            'title' => 'A session is waiting for its end to be confirmed',
            'message' => '":name" is waiting for its end to be confirmed. If nobody confirms it by :deadline, it will be confirmed automatically.',
            'message_no_date' => '":name" is waiting for its end to be confirmed. If nobody confirms it, it will be confirmed automatically.',
        ],
        'auto_confirmed' => [
            'title' => 'A session\'s end was confirmed automatically',
            'message' => 'The end of ":name" was confirmed automatically because nobody confirmed it within :hours hours of it being asked for.',
            'contest_client' => 'If something was wrong with it, you can ask for a refund or report it.',
            'contest_counsellor' => 'If something was wrong with it, you can report it.',
        ],
        'sent_for_review' => [
            'title' => 'An administrator will decide a session\'s end',
            'message' => 'The end of ":name" can\'t be confirmed automatically, so a TalkTherapy administrator will decide it. You don\'t need to do anything now.',
        ],
        'deadline' => 'If nobody confirms it by :deadline, TalkTherapy confirms it automatically.',
        // SCRUM-558 (M5): someone in the session said something is wrong with how it ended -- never who, never what.
        'disputed' => [
            'title' => 'A concern was raised about a session\'s end',
            'message' => 'Someone in ":name" raised a concern about how it ended, so a TalkTherapy administrator will decide it. It won\'t be confirmed automatically. You don\'t need to do anything now.',
        ],
        // SCRUM-558 (M5): an administrator decided it. Never their name or their reasons.
        'decided_held' => [
            'title' => 'A session\'s end was confirmed by TalkTherapy',
            'message' => 'A TalkTherapy administrator reviewed ":name" and confirmed its end.',
        ],
        'decided_abandoned' => [
            'title' => 'A session was closed by TalkTherapy',
            'message' => 'A TalkTherapy administrator reviewed ":name" and closed it as abandoned. It isn\'t billed as a session.',
            'refund_client' => 'If you paid for it, you can ask for a refund from your payments page.',
        ],
    ],
    // SCRUM-558: on the session bar and the session list, while a session waits for its end to be confirmed. Never says
    // the session took place.
    'end_notice' => [
        'review' => 'An administrator is deciding this session\'s end.',
        'deadline' => 'Confirms automatically on :date unless someone confirms it or raises a concern.',
        'due' => 'Confirms automatically within the hour unless someone confirms it or raises a concern first.',
    ],
    // SCRUM-558 (M5): "Something's wrong with this session" -- the confirming side (or whoever asked) asks an administrator
    // to decide a session's end instead of confirming it.
    'dispute' => [
        'action' => 'Something\'s wrong with this session',
        'title' => 'Something\'s wrong with this session?',
        'message' => 'Tell the TalkTherapy team what went wrong. An administrator will decide whether this session took place, and it won\'t be confirmed automatically meanwhile. The other people in the session are told a concern was raised, but not what you wrote or who wrote it.',
        'reason_label' => 'What went wrong (10 to 1000 characters)',
        'confirm' => 'Send to the team',
        'sent' => 'Sent. An administrator will look at this session.',
        'errors' => [
            'not_allowed' => 'You are not allowed to do that with this session.',
            'not_waiting' => 'This session isn\'t waiting for its end to be confirmed any more.',
            'already_in_review' => 'An administrator is already reviewing this session.',
            'reason' => 'Say what went wrong in 10 to 1000 characters.',
        ],
    ],
    // SCRUM-539: the server's refusals when a session's start or end is asked for at the wrong time or by the wrong person.
    'errors' => [
        'cannot_end' => 'Only a session that has started can be ended.',
        'already_finished' => 'This session has already finished, so it can no longer be ended.',
        'asker_gone' => 'Whoever asked for this is no longer on the platform, so only an administrator can confirm it.',
        // SCRUM-556: a session that really happened can't be undone by its participants.
        'abandon_waiting_to_end' => 'This session is waiting for its end to be confirmed, so it can no longer be abandoned.',
        'abandon_after_end' => 'This session has passed its end time, so it can no longer be abandoned. End it instead.',
        // SCRUM-559: abandoning stops at the halfway point of the booked time.
        'abandon_after_halfway' => 'Half of this session\'s booked time has passed, so it can no longer be abandoned. End it once its end time passes.',
        'start_waiting_to_end' => 'This session is waiting for its end to be confirmed, so it can\'t be started again.',
        'abandon_finished' => 'This session has already finished, so it can no longer be abandoned.',
        // SCRUM-556 (security M1): ending or deleting a therapy or group would close such a session unbilled.
        // SCRUM-558: no "contact support" any more -- an end nobody confirms is confirmed automatically at its deadline,
        // or an administrator decides it. The first is for a session past its end (or waiting with no recorded time).
        'therapy_has_session_to_end' => 'A session here is waiting for its end to be confirmed, or has run past its end time. End the session, or confirm its end if the other side asked for it. An end nobody confirms is confirmed automatically after a while, or decided by an administrator.',
        'therapy_session_waiting_to_end' => 'A session here is waiting for its end to be confirmed. Confirm it if the other side asked for it; otherwise it is confirmed automatically on :deadline. You can end or delete this after that.',
        'therapy_session_end_in_review' => 'A session here is waiting for an administrator to decide how it ended. You can end or delete this once that is done.',
        'start_finished' => 'This session has already finished, so it can\'t be started again.',
        // SCRUM-558 (M5 review): while an administrator decides a session's end, nobody confirms, abandons or restarts it.
        'end_in_review' => 'An administrator is deciding this session\'s end.',
        'end_in_review_admin' => 'This session\'s end is waiting for a decision. Decide it from Sessions awaiting a decision.',
    ],
];

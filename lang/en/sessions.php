<?php

// SCRUM-525 (UI-16): a session's card (Components/SessionBadge.vue) and the one session form
// (Components/SessionFormModal.vue).
return [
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
    ],
    // SCRUM-539: the server's refusals when a session's start or end is asked for at the wrong time or by the wrong person.
    'errors' => [
        'cannot_end' => 'Only a session that has started can be ended.',
        'already_finished' => 'This session has already finished, so it can no longer be ended.',
        'asker_gone' => 'Whoever asked for this is no longer on the platform, so only an administrator can confirm it.',
        // SCRUM-556: a session that really happened can't be undone by its participants.
        'abandon_waiting_to_end' => 'This session is waiting for its end to be confirmed, so it can no longer be abandoned.',
        'abandon_after_end' => 'This session has passed its end time, so it can no longer be abandoned. End it instead.',
        'start_waiting_to_end' => 'This session is waiting for its end to be confirmed, so it can\'t be started again.',
        'abandon_finished' => 'This session has already finished, so it can no longer be abandoned.',
        // SCRUM-556 (security M1): ending or deleting a therapy or group would close such a session unbilled.
        // SCRUM-558: no "contact support" any more -- an end nobody confirms is confirmed automatically at its deadline,
        // or an administrator decides it. The first is for a session past its end (or waiting with no recorded time).
        'therapy_has_session_to_end' => 'A session here is waiting for its end to be confirmed, or has run past its end time. End the session, or confirm its end if the other side asked for it. An end nobody confirms is confirmed automatically after a while, or decided by an administrator.',
        'therapy_session_waiting_to_end' => 'A session here is waiting for its end to be confirmed. Confirm it if the other side asked for it; otherwise it is confirmed automatically on :deadline. You can end or delete this after that.',
        'therapy_session_end_in_review' => 'A session here is waiting for an administrator to decide how it ended. You can end or delete this once that is done.',
        'start_finished' => 'This session has already finished, so it can\'t be started again.',
    ],
];

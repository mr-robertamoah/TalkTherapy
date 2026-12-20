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
    // SCRUM-539: the server's refusals when a session's start or end is asked for at the wrong time or by the wrong person.
    'errors' => [
        'cannot_end' => 'Only a session that has started can be ended.',
        'already_finished' => 'This session has already finished, so it can no longer be ended.',
        'asker_gone' => 'Whoever asked for this is no longer on the platform, so only an administrator can confirm it.',
    ],
];

<?php

// SCRUM-525 (UI-16): a discussion's chat page (Pages/Discussion/Chat.vue) -- counsellors talking about a therapy.
return [
    'chat' => [
        // :name is the discussion's.
        'head' => 'Discussion chat – :name',
        'untitled' => 'Discussion chat',
        'heading' => ':name chat',
        'back' => 'Back to therapy',
        'no_more' => 'No more messages.',
        'empty' => 'No messages yet. Write the first one below.',
        'empty_read_only' => 'No messages yet.',
        'load_failed' => 'Failed to get messages for the discussion. Please try again shortly.',
        'connection_lost' => 'Connection lost. Trying to reconnect…',
        'connection_restored' => 'Connection restored.',
    ],
    // SCRUM-606: the details tab of a discussion's dialog (Components/DiscussionModal.vue).
    'details' => [
        'created' => 'Created :time',
        'open_chat' => 'Go to discussion chat',
        'description' => 'Description',
        'session' => 'Session',
        'no_session' => 'No session.',
        'dates' => 'Dates',
        'starts' => 'Starts',
        'was_to_start' => 'Was to start',
        'started' => 'Started',
        'ends' => 'Ends',
        'was_to_end' => 'Was to end',
        'ended' => 'Ended',
    ],
];

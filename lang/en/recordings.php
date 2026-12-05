<?php

// SCRUM-493 (TT-3.4f): the session recordings lists -- on a therapy's page, on "What we hold about you" and on the
// administrator's report page (SessionRecordingsList.vue, YourDataRecordings.vue). A main-bundle group (shown on
// several pages). Never says who asked, agreed, withdrew or deleted, nor why a recording is set to be deleted (a
// complaint is never mentioned to a participant). To be covered by SCRUM-364's legal review with the rest of the
// recording wording (SCRUM-494).
return [
    'list' => [
        'title' => 'Session recordings',
        'intro' => 'Recordings of sessions in this therapy that you both agreed to.',
        'suspended_intro' => "While your account is suspended you can still delete the session recordings you are in. They can't be played until the suspension ends.",
        'admin_intro' => 'Recordings of the reported session or therapy. Each time you play one, it is recorded in the content access log.',
        'empty' => 'There are no session recordings.',
        'columns' => [
            'recorded' => 'Recorded',
            'length' => 'Length',
            'deletion' => 'Deletion',
        ],
        'duration' => [
            'minutes' => ':count minute|:count minutes',
            'under_a_minute' => 'Under a minute',
            'unknown' => 'Not known yet',
        ],
        'states' => [
            'preparing' => 'Being prepared',
            'set_to_delete' => 'Set to be deleted',
        ],
        'no_date' => 'Not set yet',
        'play' => 'Play',
        'play_label' => 'Play the recording from :date',
        'playing' => 'Recording from :date',
        'close_player' => 'Close the player',
        'play_failed' => "This recording can't be played right now.",
        'delete' => 'Delete',
        'delete_label' => 'Delete the recording from :date',
        'confirm_title' => "Delete this session's recording?",
        'confirm_body' => "This deletes every recording of that session, for both of you, and recording can't be asked for again in that session.",
        'confirm' => 'Delete recording',
        'cancel' => 'Cancel',
        'deleted' => "The session's recording is set to be deleted.",
        'delete_failed' => "The recording couldn't be deleted. Please try again.",
    ],
    // "What we hold about you" (YourDataRecordings.vue).
    'your_data' => [
        'title' => 'Session recordings',
        'count' => 'You are in :count session recording.|You are in :count session recordings.',
        'none' => 'You are not in any session recordings.',
        'more' => 'The :shown most recent are listed here.',
        'why' => 'So a session can be listened back to. A session is only recorded, as sound only, if both people in it agree.',
        'kept' => 'Normally :days days from the recording, then deleted. Either person in the session can delete it sooner, here or on the therapy\'s page. If you close your account, the recordings you are in are deleted.',
        'who' => 'The people in the session. The TalkTherapy team may listen to one only when it is needed to look into a concern, and each time is recorded.',
    ],
];

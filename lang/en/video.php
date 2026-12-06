<?php

// SCRUM-492 (TT-3.4e): the video call panel's session-recording text (VideoRecordingIndicator.vue,
// VideoRecordingControls.vue); SCRUM-498: the carried speaking floor's notices (useVideoSession.js). The rest of the
// call panel isn't translated yet.
return [
    // SCRUM-498 (TT-3.3-follow-up-1c): a group member's floor kept across an automatic rejoin.
    'speaking' => [
        // Given back after reconnecting -- always muted, camera off.
        'floor_carried' => 'You were reconnected and can still speak. Unmute when you\'re ready.',
        // The video service failed to give it back (a 502). A refusal says nothing at all.
        'floor_not_resumed' => 'We couldn\'t give you back your permission to speak just now. Raise your hand to ask again.',
    ],
    'recording' => [
        // The persistent indicator, seen by both people.
        'indicator' => [
            'recording' => 'Recording',
            'requested' => 'Asking to record…',
        ],
        // Said once by screen readers when the indicator changes.
        'announce' => [
            'recording' => 'This call is being recorded.',
            'requested' => 'Asking to record this call.',
            'stopped' => 'This call is no longer being recorded.',
        ],
        'ask' => [
            'action' => 'Ask to record',
            'busy' => 'Asking…',
            'hint' => 'Audio only, and only if you both agree.',
        ],
        // The consent dialog. Each wording is kept under its version (config video.recording.consent_wording_version,
        // stored with every answer): new wording is a new versioned block and a new version, never an edit of an old
        // one. Wording still to be covered by SCRUM-364's legal review before recording is switched on.
        'consent' => [
            'v2026_12_04' => [
                'title' => 'Record this call?',
                'intro' => 'A request has been made to record this call. It is only recorded if both of you agree.',
                'audio_only' => 'Only sound is recorded, not video.',
                'continues' => 'Once recording starts, it continues until the call ends or one of you turns it off, even if one of you leaves the call.',
                'retention' => 'The recording is normally kept for :count day, then deleted.|The recording is normally kept for :count days, then deleted.',
                'stop' => 'Either of you can turn recording off for the rest of this session at any time.',
                'decline' => 'If you choose "Don\'t record", nothing is sent: the request ends after a short while, just as if nobody had answered.',
            ],
            'agree' => 'Agree',
            'agree_busy' => 'Agreeing…',
            'decline' => 'Don\'t record',
            // The request's wording version isn't one this page knows (a newer deployment) -- never agree to unseen text.
            'unknown_version' => 'This request uses wording this page doesn\'t have yet. Reload the page to read it before answering.',
            'agreed' => 'You agreed. Recording starts once both of you have agreed.',
            // Review 4: in the panel, for a request this person closed that is still open -- reopens the dialog.
            'reopen' => 'Answer the recording request',
        ],
        'withdraw' => [
            // While something is asked for or recording.
            'action' => 'Stop recording for this session',
            'confirm_title' => 'Stop recording for the rest of this session?',
            'confirm_body' => 'Recording stops, and it can\'t be asked for again in this session. What has been recorded is set to be deleted. The other person will see that recording has been turned off.',
            // While nothing is being recorded, but an earlier recording of this session exists.
            'action_delete' => 'Delete this session\'s recording',
            'confirm_title_delete' => 'Delete this session\'s recording?',
            'confirm_body_delete' => 'What has been recorded in this session is set to be deleted, and recording can\'t be asked for again in this session. The other person will see that recording has been turned off.',
            'confirm' => 'Stop recording',
            'busy' => 'Stopping…',
            'cancel' => 'Cancel',
            'done' => 'Recording is off for the rest of this session.',
        ],
        'errors' => [
            'in_progress' => 'This call is already being recorded, or about to be.',
            'too_many' => 'Please wait a moment and try again.',
            'ask_failed' => 'Recording can\'t be asked for right now.',
            'no_longer_open' => 'This request has ended.',
            'wording_changed' => 'The recording wording has changed. Reload the page to read it.',
            'agree_failed' => 'Your answer couldn\'t be sent. Please try again.',
            'withdraw_failed' => 'Recording couldn\'t be turned off. Please try again.',
        ],
    ],
];

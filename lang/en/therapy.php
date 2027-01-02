<?php

// SCRUM-491 (TT-3.4d): text about deleting therapies and their session recordings -- on a therapy's page, the
// administrator's therapies page and report page, and what the person deleting a therapy is told.
return [
    // SCRUM-606: a topic's details dialog (Components/TopicModal.vue).
    'topic_details' => [
        'description' => 'Description',
        'sessions' => 'Sessions',
        'no_sessions' => 'No sessions linked to this topic.',
        'created' => 'Created',
    ],
    // SCRUM-602: how a public therapy's or group's people (never its counsellors) are shown to a signed-in outsider.
    'member_label' => 'Member',
    // SCRUM-602: the join dialog of a public group (JoinGroupTherapyModal.vue).
    'join_public' => [
        'notice' => 'This group is public: anyone signed in can read what is written in its free sessions, and in its paid ones unless payment is needed first. They see members as "Member", never a name.',
        'anonymous' => 'To keep your name from the group too, join anonymously.',
        'comments' => 'Comments on a public group show under the username of whoever wrote them.',
    ],
    // SCRUM-592: refused by the server (EnsureTherapyPriceCanChangeAction).
    'price' => [
        'locked' => 'The price can\'t be changed once someone has paid (or started paying) or a session has been held. The payment type, amount, currency, in-person amount and whether it is per therapy or per session stay as they are.',
    ],
    'recordings' => [
        // Told to whoever deleted the therapy (TherapyController) when a hold keeps some recordings -- deliberately
        // neutral: it neither names a complaint nor promises a date.
        'kept_after_delete' => 'Therapy deleted. Some session recordings are being retained for a review and will be deleted automatically.',
        // The administrator's report page: recordings this open report keeps from deletion.
        'held_by_report' => 'Holding :count session recording|Holding :count session recordings',
    ],
    'delete' => [
        // Shown on the page the person deleting lands on (home) -- the old client-side alert was set on the therapy
        // page just before the redirect replaced it, so it never appeared.
        'done' => 'Therapy deleted.',
        'group_done' => 'Group therapy deleted.',
        // The therapy page, for an administrator who takes no part in it.
        'admin_action' => 'delete therapy',
        'admin_group_action' => 'delete group therapy',
        'recordings_now' => "Also delete this therapy's recordings now",
        'recordings_now_hint' => 'Deletes every session recording at once, even one kept because of an open complaint.',
    ],
    // The administrator's therapies page (Admin/Therapies.vue).
    'admin' => [
        'title' => 'Therapies',
        'intro' => 'Every individual and group therapy. Open one to look at it, or delete it.',
        'search' => 'Search by a public therapy\'s name, or a client\'s or counsellor\'s name or username',
        'empty' => 'No therapies here.',
        'no_match' => 'No therapies match these filters.',
        'filters' => 'Therapy filters',
        'pages' => 'Therapy pages',
        'types' => [
            'individual' => 'individual',
            'group' => 'group',
        ],
        'columns' => [
            'name' => 'Name',
            'people' => 'Client and counsellor',
            'owner' => 'Created by',
            'status' => 'Status',
            'created' => 'Created',
            'actions' => 'Actions',
        ],
        'client' => 'Client:',
        'counsellor' => 'Counsellor:',
        'anonymous' => 'anonymous',
        'private_name' => 'Private therapy #:id',
        'private_group_name' => 'Private group therapy #:id',
        'statuses' => [
            'pending' => 'Pending',
            'in_session' => 'In session',
            'ended' => 'Ended',
        ],
        'open' => 'Open',
        'open_label' => 'Open :name',
        'delete' => 'Delete',
        'delete_label' => 'Delete :name',
        // SCRUM-538: the shared confirmation's title and one sentence.
        'confirm_title' => 'Delete this therapy?',
        'confirm' => '":name" is deleted: its sessions end and it can no longer be opened. You can\'t undo this.',
        'takes_part' => 'You take part in this therapy, so its recordings follow the usual rules rather than being deleted now.',
        'cancel' => 'Cancel',
        'deleted' => '":name" was deleted.',
        'delete_failed' => 'The therapy could not be deleted. Please try again.',
    ],
    // SCRUM-514: the session status bar under a therapy's title and at the top of its chat (Components/SessionStatusBar.vue).
    // :time is a length of time in the interface language ("12 min", "3 hr", "2 days").
    'status_bar' => [
        'session_region' => 'Current session',
        'discussion_region' => 'Current discussion',
        'session' => 'Session',
        'discussion' => 'Discussion',
        'starts_in' => 'Starts in :time',
        'ready' => 'Ready to start · :time left',
        'live' => 'Live · :time left',
        'over' => 'Running :time over',
        // Past its end and nobody ever started it (the scheduler fails it later).
        'missed' => 'Not started · ended :time ago',
        // Who else is on the therapy's page or chat right now. :name is as the server sends it -- an anonymous
        // person's is already the masked label.
        'online_one' => ':name is online',
        'online_count' => ':count online|:count online',
        'online_more' => '+:count',
        'nobody_online' => 'No one else is online yet',
        'menu_session' => 'More session actions',
        'menu_discussion' => 'More discussion actions',
        'actions' => [
            'open_chat' => 'Open chat',
            'join_video' => 'Join video',
            // SCRUM-557: joining a start the other side asked for confirms it.
            'join_and_start' => 'Join and start the session',
            'session_details' => 'Session details',
            'discussion_details' => 'Discussion details',
            'start' => 'Start session',
            'end' => 'End session',
            'abandon' => 'Abandon session',
        ],
        // SCRUM-559: shown in place of "Abandon session" once half the booked time has passed.
        'abandon_closed_halfway' => 'Half the booked time has passed, so this session can no longer be abandoned.',
        // Ending is asked first (review S1): once the other person has ended it too, it is held -- billed, and final.
        'confirm_end' => [
            'title' => 'End this session?',
            'message' => "If the other person has already ended it, this finalises the session as held: it's billed and can't be undone. Otherwise they're asked to confirm.",
            'confirm' => 'End session',
        ],
    ],
    // SCRUM-516: the message box at the bottom of every chat -- therapy, group and discussion (Components/ChatComposer.vue).
    'composer' => [
        'label' => 'Message',
        'placeholder' => 'Write a message',
        // The hint under the box, for the person's Enter setting (Preferences > Chat, SCRUM-516 follow-up). :key is Ctrl
        // or Cmd.
        'keyboard_hint' => 'Enter to send · Shift+Enter for a new line',
        'keyboard_hint_newline' => 'Enter for a new line · :key+Enter to send',
        'send' => 'Send message',
        'attach' => 'Attach a photo, picture or voice note',
        'attach_title' => 'Attach',
        'camera' => 'Take a photo',
        'voice' => 'Record a voice note',
        'file' => 'Choose a picture',
        'replying' => 'Replying to this message',
        'cancel_reply' => 'Cancel reply',
        'editing' => 'Editing your message',
        'cancel_edit' => 'Cancel editing',
        'read_only' => "You can't send messages here right now.",
        // The button on each message that opens its actions (reply, edit, delete...) -- the keyboard's way to them.
        'message_options' => 'Message options',
    ],
    // SCRUM-516: the chat's own controls around the messages (Components/TherapyComponent.vue).
    'chat' => [
        'load_older' => 'Load older messages',
        'new_messages' => 'Go to the newest messages',
        'more_items' => 'Show more',
        // SCRUM-525: the chat page's tab title, heading and way back (:name is the therapy's).
        'head' => 'Chat – :name',
        'untitled' => 'Chat',
        'heading' => ':name chat',
        'back' => 'Back to therapy',
        // SCRUM-613: the chat's session picker, topic filter and counsellor topic actions (Components/TherapyComponent.vue,
        // Components/MessageBadge.vue). :date, :status, :name and :topic are filled in.
        'loading' => 'Loading messages…',
        'no_older' => 'No older messages',
        'empty' => [
            'no_messages' => 'No messages yet.',
            'no_sessions' => 'This therapy has no sessions yet.',
            'nothing_yet' => 'No session has messages yet. Pick a session above to open it.',
            'in_person' => 'This session is in person, so it has no chat messages.',
            'gated' => 'This session\'s messages open once it is paid for.',
        ],
        'picker' => [
            'label' => 'Session',
            'option' => ':date · :status · :name',
            'with_messages' => 'With messages',
            'without_messages' => 'No messages',
            'choose' => 'Choose a session',
            'loading' => 'Loading sessions…',
            'more' => 'More sessions',
            'no_date' => 'No date',
        ],
        'topic_filter' => [
            'label' => 'Topic',
            'all' => 'All topics',
            'showing' => 'Showing messages about “:topic” from every session.',
            'clear' => 'Show all messages',
            'unnamed' => 'A topic',
        ],
        'message_topic' => 'Topic:',
        'topics' => [
            'title' => 'Topics',
            'open' => 'Topics',
            'current' => 'Current topic: :topic',
            'none' => 'No current topic',
            'create' => 'New topic',
            'set_current' => 'Set as current',
            'set_current_label' => 'Set “:topic” as the current topic',
            'is_current' => 'Current',
            'view' => 'View messages',
            'view_label' => 'View the messages about “:topic”',
            'end' => 'End current topic',
            'empty' => 'No topics yet.',
            'loading' => 'Loading topics…',
            'more' => 'More topics',
            'ended_marker' => 'End of topic',
            'setting' => 'Setting the current topic…',
            'unsetting' => 'Ending the current topic…',
            'set_done' => '“:topic” is now the current topic.',
            'set_failed' => 'The topic could not be set as current. Please try again.',
            'unset_done' => '“:topic” is no longer the current topic.',
            'unset_failed' => 'The current topic could not be ended. Please try again.',
        ],
        'too_many_requests' => 'Too many requests in a short time. Please wait a moment and try again.',
    ],
    // SCRUM-515: the therapy page's header (status, main actions, the "More" menu) and its sections, for individual
    // and group therapies alike.
    'page' => [
        'created' => 'Created :time',
        'group' => 'Group therapy',
        'status' => [
            'active' => 'Active',
            'paused' => 'Paused',
            'waiting' => 'Waiting for a counsellor',
            'ended' => 'Ended',
        ],
        'payment' => [
            'paid' => 'Paid',
            'free' => 'Free',
        ],
        'ended_note' => 'This therapy has ended, so no new sessions can be held. You can still read its history.',
        'group_ended_note' => 'This group therapy has ended, so no new sessions can be held. You can still read its history.',
        'actions' => [
            'open_chat' => 'Open chat',
            'create_session' => 'Create session',
            'propose_time' => 'Propose a time',
            'request_counsellor' => 'Request a counsellor',
            'offer_help' => 'Offer to help',
            'join_group' => 'Join group',
            'more' => 'More',
            'more_label' => 'More therapy actions',
            'create_discussion' => 'Create discussion',
            'update' => 'Edit therapy',
            'update_group' => 'Edit group therapy',
            'report' => 'Make a report',
            'end' => 'End therapy',
            'end_group' => 'End group therapy',
            'leave' => 'Leave group',
            'delete' => 'Delete therapy',
            'delete_group' => 'Delete group therapy',
        ],
        'sessions' => [
            'title' => 'Upcoming and recent sessions',
            'empty' => 'No sessions yet.',
        ],
        'topics' => [
            'title' => 'Topics',
            'empty' => 'No topics yet.',
            // SCRUM-525: under the empty list, for a participant (with an "Open chat" button).
            'empty_hint' => 'Topics are added in the chat.',
        ],
        'discussions' => [
            'title' => 'Discussions',
            'empty' => 'No discussions yet.',
            'loading' => 'Getting discussions…',
            'more' => 'Show more discussions',
        ],
        'sections' => [
            'title' => 'About this therapy',
            'group_title' => 'About this group',
            'story' => 'Background story',
            'about' => 'About',
            'participants' => 'Participants',
            'details' => 'Details',
            'payment' => 'Payment',
            'video_consent' => 'Video consent',
            'other_details' => 'Other details',
            'stats' => 'Stats',
            'chat_history' => 'Chat history',
        ],
        // SCRUM-606: the Participants section's headings.
        'participants' => [
            'counsellor' => 'Counsellor',
            'counsellors' => 'Counsellors',
            'client' => 'Client',
            'creator' => 'Created by',
        ],
        // SCRUM-606: the sections' compact tiles (TherapyStats, TherapyDetails, TherapyOtherDetails, TherapyPaymentDetails).
        'stats' => [
            'total' => 'Sessions created',
            'held' => 'Sessions held',
            'free_held' => 'Free sessions held',
            'paid_held' => 'Paid sessions held',
        ],
        'details' => [
            'payment_type' => 'Payment',
            'session_type' => 'Sessions',
            'status' => 'Status',
            'max_sessions' => 'Most sessions',
            'max_users' => 'Most members',
            'max_counsellors' => 'Most counsellors',
            'cases' => 'Therapy cases',
            'no_cases' => 'No therapy cases have been added yet.',
        ],
        'settings' => [
            'title' => 'Settings',
            'on' => 'On',
            'off' => 'Off',
            'anonymous' => 'Anonymous',
            'anonymous_hint' => 'Hides who the client is',
            'in_person' => 'In-person sessions',
            'in_person_hint' => 'Sessions can be held face to face',
            'public' => 'Public',
            'public_hint' => 'Anyone signed in can find it and read its free sessions',
            'open_join' => 'Open to join',
            'open_join_hint' => 'Anyone can join without asking first',
        ],
        'payment_details' => [
            'per_session' => 'Price per session',
            'per_therapy' => 'Price for the whole therapy',
            'online' => 'Online',
            'in_person' => 'In person',
        ],
        'member_leave_hint' => 'To leave, use "More" at the top of the page.',
        // The confirmations behind "More" (DeleteTherapyAction: unfinished sessions end, recordings are deleted -- one
        // under an open complaint is kept for a short while -- and the therapy is gone for its people).
        'delete_dialog' => [
            'title' => 'Delete this therapy?',
            'group_title' => 'Delete this group therapy?',
            'message' => "Its sessions that haven't finished end, its session recordings are deleted (one may be kept for a short while if a complaint needs it), and no one can open it again. You can't undo this.",
        ],
        'leave_dialog' => [
            'title' => 'Leave this group therapy?',
            'message' => 'You are about to leave :name.',
            'history' => "Your earlier messages stay in the group's history.",
            'history_public' => 'You can still read it, as this group is public.',
            'history_private' => 'You will no longer be able to read it.',
            'refund' => 'Nothing is refunded automatically. If you paid, you can still request a refund as usual.',
            'rejoin' => "You can join again later, following the group's usual joining rules.",
        ],
    ],

    // SCRUM-595: whether a group accepts members whose organisation pays for their place -- its creator's one-off choice.
    'sponsored_members' => [
        'label' => 'Organisation-sponsored members',
        'accepted' => "Accepted: a member's organisation can pay for their place.",
        'not_accepted' => 'Not accepted: every member pays for their own place.',
        'undecided' => 'Not chosen yet, so not accepted: every member pays for their own place.',
        'counsellor_note' => "Counsellors who join accept this setting. An organisation pays the group's listed price for a member's place, shared among the counsellors like any member's payment.",
        'decide_title' => 'Choose once: accept organisation-sponsored members?',
        'decide_body' => "If you accept, a member whose organisation covers them doesn't pay for their place: the organisation pays the listed price. You choose only once and can't change it later, so covered members never suddenly have to pay for themselves.",
        'decide_accept' => 'Accept them',
        'decide_decline' => "Don't accept them",
        'confirm_accept_title' => 'Accept organisation-sponsored members?',
        'confirm_decline_title' => "Don't accept organisation-sponsored members?",
        'confirm_message' => "This can't be changed later.",
        'saved' => "Saved. This choice can't be changed.",
        'already_decided' => "This group's choice about organisation-sponsored members has already been made and can't be changed.",
        // SCRUM-595 (decision D): its creator's account is gone -- an administrator makes the one-off choice instead.
        'admin_decide_body' => "This group's creator no longer has an account, so as an administrator you can make its one-off choice. It is recorded in the admin audit and can't be changed later.",
        // Only a paid, not-ended group without a choice yet (DecideGroupSponsoredMembersAction).
        'not_open' => 'This choice is only made once, for a paid group that is still running.',
        // A member whose organisation would otherwise cover their place, told why it doesn't (GroupPlaceCover::TOLD).
        'not_covered_own_group' => "Your organisation doesn't pay for places in groups you created, so you pay for your place yourself.",
        'not_covered_no_cap' => "Your organisation hasn't set how much it pays for a group place yet, so you pay for your place yourself.",
        'not_covered_over_cap' => "This group's price is above what your organisation pays for a group place, so you pay for your place yourself.",
        // SCRUM-616: a group paid per session -- the offer is worked out for each session, at its own price.
        'not_covered_over_cap_session' => "This session's price is above what your organisation pays for a group place, so you pay for it yourself.",
    ],
    // SCRUM-595: cover by the client's organisation's retainer (TherapyPaymentDetails.vue, the session actions). SCRUM-616:
    // one-to-one therapy only -- a retainer covers no group place.
    'org_cover' => [
        'therapy_named' => "This therapy is covered under :organisation's plan with TalkTherapy -- no payment needed.",
        'unnamed' => "This is covered under an organisation's plan with TalkTherapy -- no payment needed.",
        // SCRUM-616: the client turning the cover down for one therapy (DeclineTherapyOrganizationCoverAction).
        'opt_out' => [
            'label' => "Your organisation's cover",
            'help' => "You can pay for this therapy yourself instead, for example to keep it private from your organisation. Your organisation then isn't billed for it, and isn't told why.",
            'action' => "I'll pay for this therapy myself",
            'confirm_title' => 'Pay for this therapy yourself',
            'confirm_message' => "Sessions that have already started stay covered by your organisation; from the next session, you pay yourself, and your organisation isn't billed for it. This can't be changed later.",
            'confirm' => 'pay for it myself',
            'declined' => 'You chose to pay for this therapy yourself. Sessions that had already started stay covered by your organisation; later ones are yours to pay.',
            'saved' => 'Done. You pay for this therapy yourself from the next session.',
            'already' => 'You have already chosen to pay for this therapy yourself.',
            'closed_ended' => 'This therapy has ended, so there is nothing left to pay for.',
            'closed_not_covered' => "Your organisation doesn't cover this therapy, so you already pay for it yourself.",
            'closed_already_started' => 'A session of this therapy has already started, so it stays covered by your organisation: it is paid for as a whole.',
        ],
    ],

    // SCRUM-525 (UI-16): the rest of the therapy page (Pages/UnifiedTherapy.vue) -- its tab title, the invitation-link
    // panels, the "find a counsellor / offer to help" dialog, the session dialog, ending the therapy, and what it says
    // after each action.
    'head' => [
        'title' => 'Therapy – :name',
        'group_title' => 'Group therapy – :name',
        'untitled' => 'Therapy',
        'untitled_group' => 'Group therapy',
    ],
    'links' => [
        'counsellor_title' => 'Counsellor links',
        'counsellor_help' => 'Give a link to any counsellor. Once they use it, they are assigned to this therapy. Each link works once.',
        'counsellor_help_group' => 'Give a link to a counsellor. Once they use it they join this group as one of its counsellors. Each link works once.',
        'member_title' => 'Member links',
        'member_help' => "Give a link to someone you want in this group. They join without waiting for your approval once they confirm on the group's page, choosing whether to be anonymous. Each link works once.",
        'counsellor_empty' => 'No counsellor links yet.',
        'member_empty' => 'No member links yet.',
        'empty' => 'No links yet.',
        'more' => 'Show more links',
        'get' => 'Get a link',
        'creating' => 'Creating a link…',
        'loading' => 'Loading links…',
    ],
    'assistance' => [
        'title_find' => 'Find a counsellor',
        'title_offer' => 'Offer to help',
        'loading_counsellors' => 'Loading counsellors',
        'sending_request' => 'Sending your request',
        'sending_offer' => 'Sending your offer',
        'help' => 'Search counsellors, select the ones you want and send the request. You can send it to more than one counsellor.',
        'search' => 'Search for a counsellor',
        'more' => 'Show more counsellors',
        'no_results' => 'No counsellors found.',
        'selected' => 'Selected counsellors',
        'none_selected' => 'No counsellor selected yet.',
        'offer_note' => "The client is asked to accept your offer. You'll be told when they do.",
        'offer_note_group' => "The group's creator is asked to accept your offer. You'll be told when they do.",
        'send_request' => 'Send request',
        'send_offer' => 'Send offer',
        'sent_request' => 'Your request has been sent to the counsellors you chose.',
        'sent_offer' => 'Your offer to help has been sent.',
        'failed_request' => 'Your request for a counsellor failed. Please try again in a short while.',
        'failed_offer' => 'Your offer to help failed. Please try again in a short while.',
    ],
    'session_dialog' => [
        'title' => 'Session actions',
        // :organization is the organisation's name -- shown only to the client, or on a public, non-anonymous therapy.
        'covered_named' => "This session is covered under :organization's plan with TalkTherapy -- no payment needed.",
        'covered' => "This session is covered under an organisation's plan with TalkTherapy -- no payment needed.",
        'pay' => 'Pay now',
        'pay_again' => 'Try payment again',
        'paid' => 'Paid',
        'refunded' => 'Refunded',
        'refund_pending' => 'Refund requested -- pending admin review.',
        'refund_declined' => 'Your previous refund request was declined. You may request again below.',
        'refund_request' => 'Request a refund',
        'refund_reason' => 'Why are you requesting a refund?',
        'refund_submit' => 'Submit',
        'refund_cancel' => 'Cancel',
        'refund_submitting' => 'Submitting your refund request',
        'refund_reason_short' => 'Please give at least 10 characters explaining why you are requesting a refund.',
        'refund_submitted' => 'Your refund request has been submitted for review.',
        'running' => 'Working on it…',
        'nothing' => 'No actions to perform.',
    ],
    'session_actions' => [
        'starting' => 'Starting the session…',
        'ending' => 'Ending the session…',
        'abandoning' => 'Abandoning the session…',
        'start_failed' => 'Something unfortunate happened while starting the session. Try again shortly.',
        'end_failed' => 'Something unfortunate happened while ending the session. Try again shortly.',
        'abandon_failed' => 'Something unfortunate happened while abandoning the session. Try again shortly.',
        'abandon_confirm' => [
            'title' => 'Abandon this session?',
            'message' => "The session ends now for everyone in it, and it can't be continued or started again.",
            'confirm' => 'Abandon session',
        ],
    ],
    'end_dialog' => [
        'title' => 'End this therapy?',
        'group_title' => 'End this group therapy?',
        'message' => "Ending closes this therapy for good: its sessions that haven't been held end, no new sessions can be held, and any open offers to help close. You can't undo this.",
        'group_message' => "Ending closes this group for good: its sessions that haven't been held end, and no new sessions can be held. You can't undo this.",
        'confirm' => 'End therapy',
        'ended' => 'Your therapy has been ended.',
    ],
    'alerts' => [
        'another_counsellor' => 'Your response was sent, but another counsellor may have already accepted.',
        'responded' => 'You have responded to the request.',
        'joined' => 'You have joined this group therapy.',
        'join_pending' => 'Your request to join this group therapy has been sent and is waiting for approval.',
        'left' => 'You have left this group therapy.',
        'membership_responded' => 'You have responded to the membership request.',
        'proposal_accepted' => 'You have accepted the proposed session time.',
        'proposal_responded' => 'You have responded to the proposal.',
    ],
];

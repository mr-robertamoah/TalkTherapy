<?php

// SCRUM-483 (TT-9.3e): generic shared components with text of their own -- the alert (toast) and the guided-tour help
// button and dialog. What the layout itself shows is in `layout`.
// SCRUM-484 (TT-9.3f): and the small shared pieces the counsellor surfaces show -- the avatar's placeholder, the edit
// button, the copy-a-link field, the "matches your preferences" mark and the fee-waived badge.
return [
    // The close button's mark on an alert or dialog.
    'close_mark' => 'x',
    // SCRUM-510: the spoken name of a dialog's or alert's close (X) button.
    'close' => 'Close',
    // SCRUM-527: the shared page links under a long list.
    'pagination' => [
        'label' => 'Pages',
        'previous' => 'Previous',
        'next' => 'Next',
        'page' => 'Page :page',
    ],
    // SCRUM-513: the shared confirmation dialog's own words (callers name the action on the confirm button).
    'confirm' => [
        'confirm' => 'Confirm',
        'cancel' => 'Cancel',
        'reason' => 'Reason',
        'reason_optional' => 'Reason (optional)',
        'reason_required' => 'Give a reason to continue.',
    ],
    // SCRUM-538: the confirmations of the shared pieces that delete something -- a title, one sentence saying what is
    // lost, and the confirm button's words.
    'confirm_actions' => [
        'delete_comment' => [
            'title' => 'Delete this comment?',
            'message' => "Your comment is removed from the post for everyone. You can't undo this.",
            'confirm' => 'Delete comment',
        ],
        'delete_post' => [
            'title' => 'Delete this post?',
            'message' => "The post, and any pictures or files in it, is removed for everyone. You can't undo this.",
            'confirm' => 'Delete post',
        ],
        'delete_link' => [
            'title' => 'Delete this link?',
            'message' => "The link stops working at once, so no one can use it any more. You can't undo this.",
            'confirm' => 'Delete link',
        ],
        'delete_message_for_me' => [
            'title' => 'Delete this message for you?',
            'message' => "The message disappears from this chat for you only -- everyone else still sees it. You can't undo this.",
            'confirm' => 'Delete for me',
        ],
    ],
    'guided_tours' => [
        'start' => 'Start the guided tour of the :page page',
        'title' => 'Guided tours',
        'loading' => 'Loading help…',
        'hint' => 'Double-click or double-tap a guided tour to see its steps.',
        'empty' => 'No guided tours yet.',
        'load_failed' => 'Something unfortunate happened. Please try again in a short while.',
    ],
    // Shown in place of a picture that hasn't been added.
    'avatar_placeholder' => 'avatar',
    'edit' => 'Edit',
    'copy_link' => [
        'copy' => 'Copy',
        'copied' => 'Copied',
        'share' => 'Share',
        'copied_status' => 'Link copied.',
        'copy_failed' => "Couldn't copy -- select the link and copy it yourself.",
    ],
    'preference_match' => 'Matches your preferences',
    // Money whose platform fee was waived; :label is the badge's own word (e.g. "Commission-free"), :amount the fee.
    'fee_waived' => [
        'amount' => ':amount waived',
        'spoken' => ':label: platform fee waived',
        'spoken_amount' => ':label: platform fee of :amount waived',
    ],
    // SCRUM-485: the shared image picker (avatars, covers, logos); :label is the caller's name for the image
    // ("avatar", "cover image", "logo"), :size the limit ("5MB").
    'image_upload' => [
        'add' => 'Add :label',
        'change' => 'Change :label',
        'remove' => 'Remove :label',
        'restore' => 'Restore :label',
        'none' => 'No :label',
        'wrong_type' => ':label must be a jpg, png, or webp image.',
        'too_big' => ':label must be smaller than :size.',
    ],
    // SCRUM-508: the one picker for attaching cases, languages, religions, professions, topics and sessions (on the
    // preferences page, the therapy, session and topic forms and the counsellor's profile dialogs), and its "add one"
    // dialog. :thing / :things are the kind's own words, from `kinds`.
    'picker' => [
        'kinds' => [
            'cases' => ['one' => 'case', 'many' => 'cases'],
            'languages' => ['one' => 'language', 'many' => 'languages'],
            'religions' => ['one' => 'religion', 'many' => 'religions'],
            'professions' => ['one' => 'profession', 'many' => 'professions'],
            'topics' => ['one' => 'topic', 'many' => 'topics'],
            'sessions' => ['one' => 'session', 'many' => 'sessions'],
        ],
        'search' => 'Search :things',
        'choices' => ':things to choose from',
        'no_match' => 'No :things match ":search".',
        'none' => 'No :things to choose from yet.',
        'load_failed' => "Couldn't load :things.",
        'try_again' => 'Try again',
        'loading' => 'Loading :things…',
        'load_more' => 'Load more :things',
        'not_found' => "Can't find it?",
        'add' => 'Add a :thing',
        'chosen' => 'Chosen :things',
        'count' => ':count of :max',
        'count_unlimited' => ':count chosen',
        'none_chosen' => 'None chosen yet.',
        'full' => "That's the most you can choose. Remove one to pick another.",
        'one_only' => 'You can choose one. Choosing another replaces it.',
        'remove' => 'Remove :name',
        // Announced (a polite live region) when a new one is added, and when a chip is tapped with no room for it.
        'added_chosen' => ':name added and chosen.',
        'added_full' => ":name added. You're at the limit, so it isn't chosen.",
        'blocked' => "You can't choose :name: that's the most you can choose. Remove one to pick another.",
        'add_dialog' => [
            'title' => 'Add a :thing',
            'intro' => "It's added to the list for everyone, and chosen here.",
            'name' => 'Name',
            'description' => 'Description (optional)',
            'about' => 'About (optional)',
            'cancel' => 'Cancel',
            'add' => 'Add',
            'adding' => 'Adding…',
            'failed' => "That couldn't be added.",
            'try_later' => 'Something went wrong. Please try again later.',
        ],
    ],
    // SCRUM-561: a money record made while payments were simulated (a testing server) -- no real money moved.
    'simulated' => [
        'label' => 'Simulated',
        'spoken' => 'Simulated: no real money moved',
        // SCRUM-565: above a payout account form while payments are simulated -- nothing is checked with a bank.
        'payout_details_warning' => "Payments are simulated on this server. Don't enter real bank or mobile money details: nothing is checked with a bank, any number is accepted and saved as a simulated account, and nothing is ever paid to it.",
    ],
];

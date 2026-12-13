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
    // SCRUM-513: the shared confirmation dialog's own words (callers name the action on the confirm button).
    'confirm' => [
        'confirm' => 'confirm',
        'cancel' => 'cancel',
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
            'confirm' => 'delete comment',
        ],
        'delete_post' => [
            'title' => 'Delete this post?',
            'message' => "The post, and any pictures or files in it, is removed for everyone. You can't undo this.",
            'confirm' => 'delete post',
        ],
        'delete_link' => [
            'title' => 'Delete this link?',
            'message' => "The link stops working at once, so no one can use it any more. You can't undo this.",
            'confirm' => 'delete link',
        ],
        'delete_message_for_me' => [
            'title' => 'Delete this message for you?',
            'message' => "The message disappears from this chat for you only -- everyone else still sees it. You can't undo this.",
            'confirm' => 'delete for me',
        ],
    ],
    'guided_tours' => [
        'start' => 'Start Guilded Tour on :page page',
        'title' => 'Guided Tours',
        'loading' => 'getting help',
        'hint' => 'double click/tap a Guided Tour to view steps',
        'empty' => 'no guided tours',
        'load_failed' => 'Something unfortunate happened. Please try again in a short while.',
    ],
    // Shown in place of a picture that hasn't been added.
    'avatar_placeholder' => 'avatar',
    'edit' => 'edit',
    'copy_link' => [
        'copy' => 'copy',
        'copied' => 'copied',
        'share' => 'share',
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
        'add' => 'add :label',
        'change' => 'change :label',
        'remove' => 'remove :label',
        'restore' => 'restore :label',
        'none' => 'no :label',
        'wrong_type' => ':label must be a jpg, png, or webp image.',
        'too_big' => ':label must be smaller than :size.',
    ],
    // SCRUM-485: a pickable item (a case, language, religion...) with its options.
    'preference_item' => [
        'select' => 'select',
        'show_details' => 'show details',
        'no_details' => 'no detail/description for now',
    ],
];

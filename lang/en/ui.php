<?php

// SCRUM-483 (TT-9.3e): generic shared components with text of their own -- the alert (toast) and the guided-tour help
// button and dialog. What the layout itself shows is in `layout`.
// SCRUM-484 (TT-9.3f): and the small shared pieces the counsellor surfaces show -- the avatar's placeholder, the edit
// button, the copy-a-link field, the "matches your preferences" mark and the fee-waived badge.
return [
    // The close button's mark on an alert or dialog.
    'close_mark' => 'x',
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
];

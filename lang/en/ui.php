<?php

// SCRUM-483 (TT-9.3e): generic shared components with text of their own -- the alert (toast) and the guided-tour help
// button and dialog. What the layout itself shows is in `layout`.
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
];

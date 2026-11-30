<?php

// SCRUM-480 (TT-9.3b): lines shared across the app, worded once -- read by both PHP (__('common.…')) and Vue (t('common.…')).
// Keys are `group.area.purpose`, never the English text; placeholders are `:name`; plurals spell out their ranges
// ({0} …|{1} …|[2,*] …).
return [
    'app' => [
        'name' => 'TalkTherapy',
    ],
    // SCRUM-482: the generic failure message (App\Support\FailureResponse) -- here, not in a server-only group, so the
    // pages that show the same words themselves can use this line too.
    'errors' => [
        'generic' => 'Something unfortunate happened. Please try again shortly.',
        // SCRUM-483: the same message as many dialogs word it themselves ("later").
        'try_later' => 'Something unfortunate happened. Please try again later.',
    ],
    'locale' => [
        'label' => 'Language',
        'change_failed' => "We couldn't change the language. Please try again.",
    ],
];

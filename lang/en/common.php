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
        // SCRUM-569: a page opened before an update sent something the server no longer accepts.
        'reload' => 'Something changed since this page was opened. Please reload the page and try again.',
    ],
    'locale' => [
        'label' => 'Language',
        'change_failed' => "We couldn't change the language. Please try again.",
        // SCRUM-485: the button beside a language picker (the guest footer, the profile's "Display language").
        'change' => 'Change',
        // SCRUM-485: the one-time offer to someone whose browser asks for another enabled language. The server words
        // these in *that* language (Locales::offer()), so this English is only the fallback; :language is the
        // language's name in itself ("Français").
        'offer' => [
            'label' => 'Language suggestion',
            'question' => 'Would you like to use TalkTherapy in :language?',
            'switch' => 'Switch',
            'keep' => 'Keep English',
        ],
    ],
];

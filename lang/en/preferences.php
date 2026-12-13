<?php

// SCRUM-525 (UI-16): the preferences page (/preferences, Pages/Preferences.vue). The chat box setting is
// profile.chat_preferences.*.
return [
    'title' => 'Preferences',
    'help' => 'Get help with the preferences page',
    'invitation' => 'You opened an invitation link before signing up. Your preferences can wait.',
    'invitation_continue' => 'Continue to your invitation',
    'heading' => 'Set your preferences',
    'intro' => 'You can set them now or later -- change them any time.',
    'profile_link' => 'Your profile',
    'profile_link_title' => 'Go to your profile',
    'match' => 'Therapies, groups and counsellors that match your preferences are shown first, with this mark. Only you see it.',
    'anonymity' => [
        'title' => 'Anonymity',
        'about' => "Most people feel more open when they stay anonymous. With this on, you're anonymous in every therapy you start, unless you change it here or for that therapy.",
        'label' => 'Automatically stay anonymous',
    ],
    'kinds' => [
        'cases' => [
            'title' => 'Cases',
            'about' => 'The cases you choose help us show you public therapies about them first, and counsellors who handle them.',
        ],
        'languages' => [
            'title' => 'Languages',
            'about' => 'The languages you choose help us show you therapies and counsellors you can talk with first.',
        ],
        'religions' => [
            'title' => 'Religions',
            'about' => "Some people find it easier to talk with someone who shares their faith. You can skip this if it doesn't matter to you.",
        ],
    ],
    'unsaved' => 'You have unsaved changes.',
    'save' => 'Save preferences',
    'saved' => 'Your preferences are saved.',
    'save_failed' => "Your preferences couldn't be saved. Please try again.",
];

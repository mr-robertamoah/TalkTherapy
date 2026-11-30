<?php

// SCRUM-480 (TT-9.3b): lines shared across the app, worded once -- read by both PHP (__('common.…')) and Vue (t('common.…')).
// Keys are `group.area.purpose`, never the English text; placeholders are `:name`; plurals spell out their ranges
// ({0} …|{1} …|[2,*] …).
return [
    'locale' => [
        'label' => 'Language',
        'change_failed' => "We couldn't change the language. Please try again.",
    ],
];

<?php

// SCRUM-587: an administrator can also be a client. Where an admin power would reach their own care -- a counsellor caring
// for them or someone in their care, that person, a request or a support message about them -- they are refused with one
// of these, and lists show such rows only as "involved". App\Exceptions\AdminInvolvedException, App\Support\AdminAuthority.
return [
    'involvement' => [
        'counsellor' => 'You\'re a client of this counsellor, so another administrator has to handle this.',
        'person' => 'This is about you or someone in your care, so another administrator has to handle this.',
        'request' => 'This request involves you or someone in your care, so another administrator has to handle this.',
        'organisation' => 'You or someone in your care is part of this organisation, so another administrator has to handle this.',
        'support_message' => 'This message involves you or your care, so another administrator has to handle it.',
        'counsellor_row' => 'You or someone in your care is involved with this counsellor, so another administrator handles this.',
        'row' => 'Involves you or someone in your care: another administrator handles this.',
    ],
];

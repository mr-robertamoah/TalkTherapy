<?php

// SCRUM-491 (TT-3.4d): text on a therapy's page. So far only the administrator's choice, when deleting an individual
// therapy, to delete its session recordings at once (otherwise a session under an open complaint keeps its recordings
// for a short while).
return [
    'delete' => [
        'recordings_now' => "Also delete this therapy's recordings now",
        'recordings_now_hint' => 'Deletes every session recording at once, even one kept because of an open complaint.',
    ],
];

<?php

// SCRUM-491 (TT-3.4d): text on a therapy's page. So far only the administrator's choice, when deleting an individual
// therapy, to delete its session recordings at once (otherwise a session under an open complaint keeps its recordings
// for a short while).
return [
    'recordings' => [
        // Told to whoever deleted the therapy (TherapyController); :days is RECORDING_DELETED_THERAPY_RETENTION_DAYS.
        'kept_after_delete' => 'Therapy deleted. Session recordings under an open complaint are kept for up to :days days, or until the complaint is closed, and then deleted.',
        // The administrator's report page: recordings this open report keeps from deletion.
        'held_by_report' => 'Holding :count session recording|Holding :count session recordings',
    ],
    'delete' => [
        'recordings_now' => "Also delete this therapy's recordings now",
        'recordings_now_hint' => 'Deletes every session recording at once, even one kept because of an open complaint.',
    ],
];

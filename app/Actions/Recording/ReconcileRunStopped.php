<?php

namespace App\Actions\Recording;

use RuntimeException;

// SCRUM-490 (review): ends one ReconcileSessionRecordingsAction run early -- its provider-call budget is spent, or the
// provider answered 429. The next run carries on.
class ReconcileRunStopped extends RuntimeException
{
    //
}

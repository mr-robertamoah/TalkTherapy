<?php

namespace App\DTOs\Recording;

// SCRUM-490 (review): RecordingProviderInterface::listProviderRecordings()'s answer. $complete is false when the
// listing stopped before the provider's end (the page cap): then "not listed" doesn't mean "not there", and the
// reconciler judges no recording by its absence.
final class ProviderRecordingList
{
    /** @param  list<ProviderRecording>  $items */
    public function __construct(
        public readonly array $items,
        public readonly bool $complete,
    ) {}
}

<?php

namespace App\Actions\Recognition;

use App\Actions\Action;
use App\Models\CounsellorRecognitionEvent;
use App\Support\AdminListFilters;
use Carbon\CarbonInterface;
use Illuminate\Pagination\LengthAwarePaginator;

// TT-7.11d2/SCRUM-474: the month's recognition audit for the admin page -- every decision and consent change on that
// month's recognitions, most recent first: what happened, to which counsellor, who did it (shown to administrators
// only; null when nobody in particular did) and when. SCRUM-555: 20 a page (AdminListFilters; it was the latest 200).
class GetRecognitionEventsAction extends Action
{
    public function execute(CarbonInterface $month, AdminListFilters $list): LengthAwarePaginator
    {
        return $list->paginate(CounsellorRecognitionEvent::query()
            ->whereHas('recognition', fn ($query) => $query->forMonth(GetRecognitionSuggestionsAction::monthStart($month)))
            ->with(['recognition.counsellor.user', 'user'])
            ->orderByDesc('id'))
            ->through(fn (CounsellorRecognitionEvent $event) => [
                'id' => $event->id,
                'event' => $event->event->value,
                'counsellorId' => $event->recognition->counsellor_id,
                'counsellorName' => $event->recognition->counsellor?->getName(),
                'actorName' => $event->user?->name,
                'from' => $event->data['from'] ?? null,
                'at' => $event->created_at?->toIso8601ZuluString(),
            ]);
    }
}

<?php

namespace App\Http\Resources;

use App\Models\Therapy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-524: one row of a client's "My sessions" list -- when, what kind, and which of their own therapies or groups it
// belongs to (its id and name, to link to it). Deliberately nothing about the people in it: no counsellor, no member,
// no who-added-it, so no anonymity rule (TherapyTrait::hidesIdentityOf) is involved or could be loosened here. The
// shape matches what Support/todaySessions.js and sessionStatus.js read (startTime, endTime, status, type, for.id,
// forType).
class ClientSessionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // Payment still due on a strictly gated therapy: no session name (GetClientUpcomingSessionsAction).
            'name' => $this->paymentLocked ? __('my_sessions.payment_needed') : $this->name,
            'paymentLocked' => (bool) $this->paymentLocked,
            'type' => $this->type,
            'status' => $this->status,
            'startTime' => $this->start_time,
            'endTime' => $this->end_time,
            'forType' => $this->for_type === Therapy::class ? 'individual' : 'group',
            'for' => $this->for ? ['id' => $this->for->id, 'name' => $this->for->name] : null,
        ];
    }
}

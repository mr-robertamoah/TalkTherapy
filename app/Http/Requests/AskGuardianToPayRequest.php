<?php

namespace App\Http\Requests;

use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Support\PayableSubject;
use Illuminate\Foundation\Http\FormRequest;

// SCRUM-624 (SCRUM-593 M6): a minor asking their guardians to pay for one of their places. The place comes only from the
// route (PayableSubject::fromRoute, as transactions.initiate.*); one that doesn't exist is a 404. Whose place it is, and who
// could pay for it, AskGuardiansToPayAction decides.
class AskGuardianToPayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [];
    }

    public function payable(): Therapy|GroupTherapy|Session
    {
        $payable = PayableSubject::fromRoute($this);

        abort_if($payable === null, 404);

        return $payable;
    }
}

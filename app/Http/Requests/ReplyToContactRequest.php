<?php

namespace App\Http\Requests;

use App\Http\Controllers\AdminSupportMessageController;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

// SCRUM-582 (SCRUM-560 M4): an administrator's reply to a support message. A refused one goes back to the message's own
// page flagged like a status change (AdminSupportMessageController::AFTER_STATUS_CHANGE), so showing it again records
// no second read.
class ReplyToContactRequest extends FormRequest
{
    public const BODY_MAX = 5000;

    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:'.self::BODY_MAX],
        ];
    }

    public function attributes(): array
    {
        return ['body' => 'reply'];
    }

    protected function failedValidation(Validator $validator)
    {
        $this->session()->flash(AdminSupportMessageController::AFTER_STATUS_CHANGE, (int) $this->route('contact'));

        parent::failedValidation($validator);
    }

    protected function getRedirectUrl()
    {
        return route('administrator.support_messages.show', ['contact' => (int) $this->route('contact')]);
    }
}

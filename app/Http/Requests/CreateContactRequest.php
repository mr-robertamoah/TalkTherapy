<?php

namespace App\Http\Requests;

use App\Enums\ContactTypeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// SCRUM-580 (SCRUM-560 M2): a "Contact us" message, from a guest or a signed-in person. Who sent it is never taken from
// the form: a signed-in sender is their own account (any name or email sent is ignored), a guest gives a name and an
// email. A signed-in sender may say which of their therapies, groups or sessions it is about (kept only if they take
// part in it -- CreateContactAction). `website` is a honeypot: hidden from people, so a value means a bot
// (SupportMessageController answers as if it was sent, and stores nothing).
class CreateContactRequest extends FormRequest
{
    public const CONTENT_MIN = 10;

    public const CONTENT_MAX = 5000;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $guest = ! $this->user();

        return [
            'type' => ['required', 'string', Rule::enum(ContactTypeEnum::class)],
            'content' => ['required', 'string', 'min:'.self::CONTENT_MIN, 'max:'.self::CONTENT_MAX],
            'organisation' => ['nullable', 'string', 'max:150'],
            ...($guest ? [
                'name' => ['required', 'string', 'min:2', 'max:100'],
                'email' => ['required', 'string', 'email:rfc', 'max:255'],
            ] : [
                'therapy' => ['nullable', 'integer', 'min:1'],
                'group' => ['nullable', 'integer', 'min:1'],
                'session' => ['nullable', 'integer', 'min:1'],
            ]),
            'website' => ['nullable'],
        ];
    }

    public function attributes(): array
    {
        return ['content' => 'message'];
    }

    public function isBot(): bool
    {
        return filled($this->input('website'));
    }

    // The middleware has already trimmed every field and made a blank one null (TrimStrings, ConvertEmptyStringsToNull).
    /** @return array{type: string, content: string, organisation: ?string, name: ?string, email: ?string} */
    public function values(): array
    {
        $guest = ! $this->user();

        return [
            'type' => $this->validated('type'),
            'content' => $this->validated('content'),
            'organisation' => $this->validated('organisation'),
            'name' => $guest ? $this->validated('name') : null,
            'email' => $guest ? $this->validated('email') : null,
        ];
    }

    /** @return array{therapy: ?int, group: ?int, session: ?int} the context asked for (signed-in senders only) */
    public function about(): array
    {
        $id = fn (string $key) => $this->user() && $this->validated($key) ? (int) $this->validated($key) : null;

        return ['therapy' => $id('therapy'), 'group' => $id('group'), 'session' => $id('session')];
    }
}

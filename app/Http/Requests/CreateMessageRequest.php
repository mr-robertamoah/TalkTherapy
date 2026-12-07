<?php

namespace App\Http\Requests;

use App\Enums\MessageTypeEnum;
use App\Support\MessageAttachmentRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateMessageRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'content' => ['nullable', 'string'],
            'type' => ['required', Rule::in(MessageTypeEnum::values())],
            'replyId' => ['nullable', 'exists:messages,id'],
            'topicId' => ['nullable', 'exists:therapy_topics,id'],
            'confidential' => ['nullable', 'boolean'],
            'fromId' => ['required', 'integer'],
            'fromType' => ['required', 'string', Rule::in(['Counsellor', 'User'])],
            'toId' => ['nullable', 'integer'],
            'toType' => ['nullable', 'string', Rule::in(['Counsellor', 'User'])],
            'forId' => ['required', 'integer'],
            'forType' => ['required', 'string', Rule::in(['Discussion', 'Session'])],
            ...MessageAttachmentRules::attachments(), // SCRUM-506: attachments were never validated
        ];
    }

    // SCRUM-385: name these fields in plain words in the default messages, not "the reply id".
    public function attributes(): array
    {
        return [
            'replyId' => 'reply',
            'topicId' => 'topic',
            'fromId' => 'sender',
            'toId' => 'recipient',
            'forId' => 'therapy',
        ];
    }
}

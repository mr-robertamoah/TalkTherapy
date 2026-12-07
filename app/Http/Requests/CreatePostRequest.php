<?php

namespace App\Http\Requests;

use App\Support\ImageUploadRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class CreatePostRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'content' => ['nullable', 'string'],
            // SCRUM-506: was 'files*' (never matched, so never ran) with mimetypes:image/* (allows svg).
            ...ImageUploadRules::attachments(),
        ];
    }
}

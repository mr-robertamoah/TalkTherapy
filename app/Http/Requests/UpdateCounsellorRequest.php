<?php

namespace App\Http\Requests;

use App\Support\ImageUploadRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCounsellorRequest extends FormRequest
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
            'deleteAvatar' => ['nullable', 'boolean'],
            'deleteCover' => ['nullable', 'boolean'],
            // ImageUploadRules is the actual enforcement -- the matching client-side check in
            // ImageUploadField.vue/imageUploadLimits.js is a UX convenience only.
            'avatar' => ImageUploadRules::rules(),
            'cover' => ImageUploadRules::rules(),
            'name' => ['nullable', 'string', 'max:255'],
            'about' => ['nullable', 'string'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:13'],
            // SCRUM-508: real ids only, each once (as PreferenceController::set()) -- a sent list
            // replaces the saved one, so an unknown id is refused rather than silently dropped.
            'selectedCases' => ['nullable', 'array'],
            'selectedCases.*' => ['integer', 'distinct', 'exists:therapy_cases,id'],
            'selectedLanguages' => ['nullable', 'array'],
            'selectedLanguages.*' => ['integer', 'distinct', 'exists:languages,id'],
            'selectedReligions' => ['nullable', 'array'],
            'selectedReligions.*' => ['integer', 'distinct', 'exists:religions,id'],
            'professionId' => ['nullable', 'integer'],
            'contactVisible' => ['nullable', 'bool'],
        ];
    }

    // SCRUM-385: name these fields in plain words in the default messages, not "the reply id".
    public function attributes(): array
    {
        return [
            'professionId' => 'profession',
        ];
    }
}

<?php

namespace App\Http\Requests;

use App\Support\ImageUploadRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class CreateHowToRequest extends FormRequest
{
    // SCRUM-506 (security review): caps how many steps (each with up to one image) one request carries.
    // Counted in steps, not files: an edit sends every existing step, unchanged ones as null.
    public const MAX_STEPS = 30;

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
            'name' => ['required', 'string'],
            'description' => ['nullable', 'string'],
            'page' => ['required', 'string'],
            'howToSteps' => ['required', 'array', 'max:'.self::MAX_STEPS],
            // SCRUM-506: step images were never validated; they're stored on the public disk.
            'howToSteps.*.file' => ['nullable', ...ImageUploadRules::attachmentRules()],
        ];
    }
}

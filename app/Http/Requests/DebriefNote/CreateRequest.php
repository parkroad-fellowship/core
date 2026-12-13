<?php

namespace App\Http\Requests\DebriefNote;

use App\Models\DebriefNote;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can(DebriefNote::permission('create'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ulid' => ['sometimes', 'ulid', 'lowercase', Rule::unique('debrief_notes', 'ulid')],
            'mission_ulid' => ['required', 'exists:missions,ulid'],
            'note' => ['required', 'string'],
        ];
    }
}

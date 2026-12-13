<?php

namespace App\Http\Requests\Soul;

use App\Enums\PRFSoulDecisionType;
use App\Models\Soul;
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
        return $this->user()->can(Soul::permission('create'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ulid' => ['sometimes', 'ulid', 'lowercase', Rule::unique('souls', 'ulid')],
            'mission_ulid' => ['required', 'exists:missions,ulid'],
            'class_group_ulid' => ['required', 'exists:class_groups,ulid'],
            'full_name' => ['required', 'string'],
            'admission_number' => ['nullable', 'string'],
            'decision_type' => [
                'nullable',
                'integer',
                Rule::in(PRFSoulDecisionType::getValues()),
            ],
            'notes' => ['nullable', 'string'],
        ];
    }
}

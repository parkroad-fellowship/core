<?php

namespace App\Http\Requests\MissionSession;

use App\Models\MissionSession;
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
        return $this->user()->can(MissionSession::permission('create'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ulid' => ['sometimes', 'ulid', 'lowercase', Rule::unique('mission_sessions', 'ulid')],
            'mission_ulid' => ['required', 'ulid', 'exists:missions,ulid'],
            'facilitator_ulid' => ['nullable', 'ulid', 'exists:members,ulid'],
            'speaker_ulid' => ['nullable', 'ulid', 'exists:members,ulid'],
            'external_speaker_ulid' => ['nullable', 'ulid', 'exists:speakers,ulid', 'prohibits:speaker_ulid'],
            'class_group_ulid' => ['nullable', 'ulid', 'exists:class_groups,ulid'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ];
    }
}

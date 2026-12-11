<?php

namespace App\Http\Requests\SoulTally;

use App\Enums\PRFSoulDecisionType;
use App\Models\SoulTally;
use App\Rules\SoulTally\UniqueDecisionForMission;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(SoulTally::permission('create')) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $missionULID = $this->input('mission_ulid');

        return [
            'mission_ulid' => ['required', 'string', 'exists:missions,ulid'],
            'decision_type' => [
                'bail',
                'required',
                'integer',
                Rule::in(PRFSoulDecisionType::getValues()),
                new UniqueDecisionForMission(is_string($missionULID) ? $missionULID : ''),
            ],
            'count' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'notes' => ['nullable', 'string'],
        ];
    }
}

<?php

namespace App\Http\Requests\MissionSubscription;

use App\Enums\PRFMissionRole;
use App\Models\Mission;
use App\Models\MissionSubscription;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        if (!$this->user()->can(MissionSubscription::permission('edit'))) {
            return false;
        }

        // Members hold the permission above; setting a role on a team is for those who run missions.
        return $this->input('mission_role') === null || $this->user()->can(Mission::permission('edit'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'mission_ulid' => ['exists:missions,ulid'],
            'member_ulid' => ['exists:members,ulid'],
            // Absent on a role-only edit, which leaves the current status alone.
            'status' => ['sometimes', 'required'],
            // A null role is dropped rather than clearing the one already held.
            'mission_role' => [
                'sometimes',
                Rule::excludeIf($this->input('mission_role') === null),
                Rule::enum(PRFMissionRole::class),
            ],
        ];
    }
}

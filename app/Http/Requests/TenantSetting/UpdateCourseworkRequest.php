<?php

namespace App\Http\Requests\TenantSetting;

use App\Models\MissionSubscription;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCourseworkRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can(MissionSubscription::permission('exempt')) === true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'hold_applications' => ['required', 'boolean'],
            // "present", not "required": an empty list clears the default coursework.
            'default_mission_course_ulids' => ['present', 'array'],
            'default_mission_course_ulids.*' => [
                'string',
                'distinct',
                // A plain database rule skips model scopes, so tenant and soft delete are named here.
                Rule::exists('courses', 'ulid')
                    ->where('tenant_id', tenancy()->tenant?->getTenantKey())
                    ->whereNull('deleted_at'),
            ],
        ];
    }
}

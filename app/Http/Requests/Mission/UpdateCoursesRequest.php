<?php

namespace App\Http\Requests\Mission;

use App\Models\Mission;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCoursesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Mission::permission('edit')) === true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // "present", not "required": an empty list removes the coursework.
            'course_ulids' => ['present', 'array'],
            'course_ulids.*' => [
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

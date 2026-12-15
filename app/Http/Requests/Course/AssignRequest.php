<?php

namespace App\Http\Requests\Course;

use App\Models\CourseGroup;
use App\Models\CourseMember;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class AssignRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->user()?->can(CourseMember::permission('create')) !== true) {
            return false;
        }

        // Assigning to a group also links the course to the group.
        return !$this->filled('group_ulid') || $this->user()->can(CourseGroup::permission('create'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'group_ulid' => ['required_without:member_ulids', 'nullable', 'string', $this->existsInTenant('groups')],
            'member_ulids' => ['required_without:group_ulid', 'array'],
            'member_ulids.*' => ['string', 'distinct', $this->existsInTenant('members')],
        ];
    }

    /**
     * A plain database rule skips model scopes, so tenant and soft delete are named here.
     */
    private function existsInTenant(string $table): Exists
    {
        return Rule::exists($table, 'ulid')->where('tenant_id', $this->tenantKey())->whereNull('deleted_at');
    }

    private function tenantKey(): string
    {
        return (string) tenancy()->tenant?->getTenantKey();
    }
}

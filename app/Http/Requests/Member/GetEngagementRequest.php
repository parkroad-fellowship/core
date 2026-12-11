<?php

namespace App\Http\Requests\Member;

use App\Models\Member;
use App\Models\MissionWrapped;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GetEngagementRequest extends FormRequest
{
    public function authorize(): bool
    {
        $member = Member::query()->where('ulid', $this->route('ulid'))->firstOrFail();

        return $this->user()?->can('forMember', [MissionWrapped::class, $member]) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'year' => ['nullable', 'integer', 'min:2000', 'max:' . now()->year],
            'include_badges' => ['nullable', 'boolean'],
            'include_comparative_stats' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Released apps may send these flags as the words "true" and "false", which the boolean rule rejects.
     */
    protected function prepareForValidation(): void
    {
        foreach (['include_badges', 'include_comparative_stats'] as $flag) {
            if (in_array($this->input($flag), ['true', 'false'], true)) {
                $this->merge([$flag => $this->input($flag) === 'true']);
            }
        }
    }
}

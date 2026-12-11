<?php

namespace App\Http\Requests\MissionWrapped;

use App\Models\Member;
use App\Models\MissionWrapped;
use App\Rules\MissionWrapped\HasMissionsInYear;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || !$user->can(MissionWrapped::permission('create'))) {
            return false;
        }

        $member = $this->targetMember();

        return $member === null || $user->can('forMember', [MissionWrapped::class, $member]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'year' => [
                'bail',
                'required',
                'integer',
                'min:2000',
                'max:' . now()->year,
                new HasMissionsInYear($this->targetMember()),
            ],
            'member_ulid' => [
                'bail',
                'nullable',
                Rule::requiredIf(fn(): bool => $this->user()?->member === null),
                'string',
                'exists:members,ulid',
            ],
        ];
    }

    /**
     * The member named by `member_ulid`, else the caller's own. An unknown ULID never falls back to the caller.
     */
    protected function targetMember(): ?Member
    {
        $ulid = $this->input('member_ulid');

        if ($ulid === null) {
            return $this->user()?->member;
        }

        return is_string($ulid) ? Member::query()->where('ulid', $ulid)->first() : null;
    }
}

<?php

namespace App\Http\Requests\Member;

use App\Models\Member;
use App\Models\MissionWrapped;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GetWrappedRequest extends FormRequest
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
            'year' => ['required', 'integer', 'min:2000', 'max:' . now()->year],
        ];
    }
}

<?php

namespace App\Http\Requests\MissionSubscription;

use App\Enums\PRFMissionSubscriptionStatus;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionSubscription;
use App\Rules\MissionSubscription\FutureOnly;
use App\Rules\MissionSubscription\Unique;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can(MissionSubscription::permission('create'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ulid' => [
                'sometimes',
                'ulid',
                'lowercase',
                Rule::unique('mission_subscriptions', 'ulid')->ignore($this->reusableSubscriptionId()),
            ],
            'mission_ulid' => [
                'required',
                'exists:missions,ulid',
                new FutureOnly(),
            ],
            'member_ulid' => [
                'required',
                'exists:members,ulid',
                new Unique($this->input('mission_ulid')),
            ],
            'notes' => ['nullable', 'string'],
        ];
    }

    /**
     * The deleted or lapsed subscription of this member to this mission, which `CreateJob` reuses,
     * so it may be applied for again with its own ulid.
     */
    private function reusableSubscriptionId(): ?int
    {
        $id = MissionSubscription::query()
            ->withTrashed()
            ->where([
                'member_id' => Member::query()
                    ->where('ulid', $this->string('member_ulid')->toString())
                    ->limit(1)
                    ->select('id'),
                'mission_id' => Mission::query()
                    ->where('ulid', $this->string('mission_ulid')->toString())
                    ->limit(1)
                    ->select('id'),
            ])
            ->where(fn(Builder $query) => $query->whereNotNull('deleted_at')->orWhereNotIn('status', [
                PRFMissionSubscriptionStatus::PENDING,
                PRFMissionSubscriptionStatus::APPROVED,
            ]))
            ->value('id');

        return is_numeric($id) ? (int) $id : null;
    }
}

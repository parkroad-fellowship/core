<?php

namespace App\Http\Requests\MissionSubscription;

use App\Enums\PRFMissionRole;
use App\Enums\PRFMissionSubscriptionStatus;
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

        // Members hold the permission above, so those who do not run missions may only withdraw themselves.
        return $this->user()->can(Mission::permission('edit')) || $this->withdrawsOwnApplication();
    }

    private function withdrawsOwnApplication(): bool
    {
        $status = $this->input('status');
        $subscription = $this->subscription();

        return (
            is_numeric($status)
            && PRFMissionSubscriptionStatus::tryFrom((int) $status) === PRFMissionSubscriptionStatus::WITHDRAWN
            && $subscription?->member?->user_id === $this->user()->id
            && !$this->changesMissionRole()
        );
    }

    private function subscription(): ?MissionSubscription
    {
        return MissionSubscription::query()->where('ulid', $this->route('ulid'))->first();
    }

    /**
     * The apps send the role already held along with a status, which changes nothing.
     */
    private function changesMissionRole(): bool
    {
        $sent = $this->input('mission_role');

        if ($sent === null) {
            return false;
        }

        $subscription = $this->subscription();

        // With none recorded, only the column default is no change.
        $current = $subscription?->mission_role ?? PRFMissionRole::MEMBER;

        return !is_numeric($sent) || PRFMissionRole::tryFrom((int) $sent) !== $current;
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

<?php

namespace App\Rules\MissionSubscription;

use App\Enums\PRFMissionSubscriptionStatus;
use App\Exceptions\CourseworkMissing;
use App\Models\MissionSubscription;
use App\Services\Missions\CourseworkCheck;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The panel forms' view of the coursework hold, on the status field, so the desk sees why
 * instead of an error page. The observer enforces it whatever the form does.
 */
class CourseworkDone implements ValidationRule
{
    public function __construct(
        private mixed $missionId,
        private mixed $memberId,
        private ?MissionSubscription $record = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $status = $value instanceof PRFMissionSubscriptionStatus
            ? $value
            : PRFMissionSubscriptionStatus::from((int) $value);

        if ($status !== PRFMissionSubscriptionStatus::APPROVED) {
            return;
        }

        $subscription = $this->record === null ? new MissionSubscription() : clone $this->record;
        $subscription->forceFill([
            'mission_id' => $this->missionId,
            'member_id' => $this->memberId,
            'status' => $status,
        ]);

        // An approval already given is not reopened by editing something else.
        if ($this->record !== null && !$subscription->isDirty(['status', 'mission_id', 'member_id'])) {
            return;
        }

        // An exemption stays with the application it was given to, as the observer has it.
        if (
            $this->record !== null
            && (
                $subscription->isDirty(['mission_id', 'member_id'])
                || $this->record->status === PRFMissionSubscriptionStatus::WITHDRAWN
            )
        ) {
            $subscription->forceFill(['exempted_by' => null, 'exempted_at' => null, 'exemption_reason' => null]);
        }

        try {
            app(CourseworkCheck::class)->ensureCanApprove($subscription);
        } catch (CourseworkMissing $exception) {
            $fail($exception->getMessage());
        }
    }
}

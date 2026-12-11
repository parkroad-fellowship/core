<?php

namespace App\Rules\SoulTally;

use App\Models\Mission;
use App\Models\SoulTally;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class UniqueDecisionForMission implements ValidationRule
{
    public function __construct(
        private readonly string $missionULID,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $exists = SoulTally::query()
            ->where('mission_id', Mission::query()->select('id')->where('ulid', $this->missionULID)->limit(1))
            ->where('decision_type', $value)
            ->exists();

        if ($exists) {
            $fail('This mission already has a total for that decision type. Update it instead.');
        }
    }
}

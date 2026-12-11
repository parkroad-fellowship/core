<?php

namespace App\Rules\MissionWrapped;

use App\Models\Member;
use App\Services\Wrapped\MemberMissions;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class HasMissionsInYear implements ValidationRule
{
    public function __construct(
        private ?Member $member,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // A year that is not a number is reported by the `integer` rule.
        if (!is_numeric($value)) {
            return;
        }

        $year = (int) $value;

        if ($this->member === null || !MemberMissions::for($this->member, $year)->exists()) {
            $fail("This member has no serviced missions in {$year}, so there is nothing to wrap up yet.");
        }
    }
}

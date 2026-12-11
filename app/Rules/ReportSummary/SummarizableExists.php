<?php

namespace App\Rules\ReportSummary;

use App\Enums\PRFReportSummaryKind;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The record to summarize exists in this tenant. An unknown type is left to the type's own rule.
 */
class SummarizableExists implements ValidationRule
{
    public function __construct(
        private readonly mixed $type,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $kind = PRFReportSummaryKind::forType($this->type);

        if ($kind !== null && $kind->findSummarizable($value) === null) {
            $fail('The selected :attribute is invalid.');
        }
    }
}

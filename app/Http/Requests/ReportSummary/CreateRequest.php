<?php

namespace App\Http\Requests\ReportSummary;

use App\Enums\PRFReportSummaryKind;
use App\Models\ReportSummary;
use App\Rules\ReportSummary\SummarizableExists;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateRequest extends FormRequest
{
    /**
     * Summarizing a record needs the right to open it. When no record resolves, validation answers.
     */
    public function authorize(): bool
    {
        if (!($this->user()?->can(ReportSummary::permission('create')) ?? false)) {
            return false;
        }

        $subject = PRFReportSummaryKind::forType($this->input('summarizable_type'))?->findSummarizable($this->input(
            'summarizable_ulid',
        ));

        return $subject === null || $this->user()->can('view', $subject);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $kind = PRFReportSummaryKind::forType($this->input('summarizable_type'));

        return [
            'summarizable_type' => ['required', 'string', Rule::in(array_keys(PRFReportSummaryKind::types()))],
            'summarizable_ulid' => ['required', 'string', new SummarizableExists($this->input('summarizable_type'))],
            'kind' => ['required', 'integer', ...($kind === null ? [] : [Rule::in([$kind->value])])],
        ];
    }
}

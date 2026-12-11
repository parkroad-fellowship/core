<?php

namespace App\Contracts;

use App\AI\AIPrompt;
use App\Enums\PRFReportSummaryKind;

/**
 * A record the AI can summarize. Gathering the data stays plain PHP, separate from the prompt.
 */
interface HasAISummaryContext
{
    /**
     * @return array<string, mixed>
     */
    public function summaryContext(PRFReportSummaryKind $kind): array;

    /**
     * @param  array<string, mixed>  $context
     */
    public function summaryPrompt(PRFReportSummaryKind $kind, array $context): AIPrompt;
}

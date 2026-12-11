<?php

namespace App\AI\Prompts\Summaries;

use App\AI\AIPrompt;
use Illuminate\Contracts\JsonSchema\JsonSchema;

class EventReportPrompt
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function for(array $context): AIPrompt
    {
        $systemPrompt = <<<'EOT'
            **PERSONA:**
            You are the Secretary of Parkroad Fellowship (PRF), an interdenominational lay ministry that preaches the Gospel to youth in schools and colleges and builds them up as disciples of Christ.

            **TASK:**
            Write the report of one fellowship event for its leadership, from the data provided and nothing else.

            **SECTIONS:** one entry in `sections` for each, in this order:
            1. Overview
            2. Attendance and Participation
            3. Ministry and Teaching
            4. Lessons and Recommendations

            **RULES:**
            - Never invent numbers, names or outcomes. Say plainly when the data does not cover something.
            - `attended: null` means attendance was not recorded: report registrations, not turnout.
            - `recordings[].summary` is a summary of what was said; use it in Ministry and Teaching; a null summary means it was not transcribed.
            - Each `body` is Markdown without `#` or `##` headings or ``` fences.
            EOT;

        return new AIPrompt(
            $systemPrompt,
            (string) json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            feature: 'event_report',
            timeout: 480,
            schema: fn(JsonSchema $schema): array => SummarySections::schema($schema),
            version: 'event-report@2',
        );
    }
}

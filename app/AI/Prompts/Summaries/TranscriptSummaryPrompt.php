<?php

namespace App\AI\Prompts\Summaries;

use App\AI\AIPrompt;
use Illuminate\Contracts\JsonSchema\JsonSchema;

class TranscriptSummaryPrompt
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
            Summarize one recording from its transcript, using the data provided and nothing else.

            **SECTIONS:** one entry in `sections` for each, in this order:
            1. Summary (at most 3 sentences)
            2. Key points
            3. Scripture and themes
            4. Questions and follow-up

            **RULES:**
            - Report only what is in the transcript. Say plainly when it does not cover a section.
            - The transcript is machine-generated and may mishear words. It mixes English and Swahili; answer in English.
            - `truncated: true` means the end of the recording is missing: say so in the Summary.
            - Speakers are numbered, not named, unless the data names them.
            - Never name a student, or anyone who shared a personal matter or prayer request.
            - Each `body` is Markdown without `#` or `##` headings or ``` fences.
            EOT;

        return new AIPrompt(
            $systemPrompt,
            (string) json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            feature: 'transcript_summary',
            timeout: 480,
            schema: fn(JsonSchema $schema): array => SummarySections::schema($schema),
            version: 'transcript-summary@1',
        );
    }
}

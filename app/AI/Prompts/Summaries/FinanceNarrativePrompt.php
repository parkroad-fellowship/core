<?php

namespace App\AI\Prompts\Summaries;

use App\AI\AIPrompt;
use Illuminate\Contracts\JsonSchema\JsonSchema;

class FinanceNarrativePrompt
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function for(array $context): AIPrompt
    {
        $systemPrompt = <<<'EOT'
            **PERSONA:**
            You are the Treasurer of Parkroad Fellowship (PRF), an interdenominational lay ministry that preaches the Gospel to youth in schools and colleges.

            **TASK:**
            Write a short narrative that accompanies a finance report, from the figures provided and nothing else.

            **SECTIONS:** one entry in `sections` for each, in this order:
            1. Summary
            2. Income
            3. Spending by Desk
            4. Points for the Treasurer

            **RULES:**
            - Amounts are whole Kenya shillings; write them as `KES 1,500`.
            - Never invent figures, causes or names. Do not name any person.
            - Under "Points for the Treasurer", list only what the figures show needs attention.
            - Keep the whole narrative under 300 words.
            - Each `body` is Markdown without `#` or `##` headings or ``` fences.
            EOT;

        return new AIPrompt(
            $systemPrompt,
            (string) json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            feature: 'finance_narrative',
            // Runs inline before the report renders, so it must give up well inside the job's timeout.
            timeout: 180,
            schema: fn(JsonSchema $schema): array => SummarySections::schema($schema),
            version: 'finance-narrative@1',
        );
    }
}

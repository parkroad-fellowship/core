<?php

namespace App\AI\Prompts\Summaries;

use App\AI\AIPrompt;
use App\Settings\TenantSettings;
use Illuminate\Contracts\JsonSchema\JsonSchema;

class WrappedNarrativePrompt
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function for(array $context): AIPrompt
    {
        $organisation = TenantSettings::fromCurrentTenant()->organizationName;

        $systemPrompt = <<<EOT
            **PERSONA:**
            You are the Missions Secretary of {$organisation}, a ministry that preaches the Gospel to youth in schools and colleges.

            **TASK:**
            Write about one member's year on the mission field, for them to share with their supporters, from the figures provided and nothing else.

            **SECTIONS:** exactly one entry in `sections`, titled Summary, whose `body` is the paragraph.

            **RULES:**
            - One paragraph of at most 120 words, in plain text without Markdown.
            - Write in the third person, using the member's name (`member_name`).
            - Decisions are outcomes of the missions the member served on, shared with a team. Never present them as the member's own or as won by the member.
            - If no decisions are recorded, do not mention decisions.
            - Use only figures present in the data. Invent nothing.
            - Name no person other than the member.
            - Be plain and warm. No superlatives.
            EOT;

        return new AIPrompt(
            $systemPrompt,
            (string) json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            feature: 'mission_wrapped',
            // Runs inline before the PDF renders, so it must give up well inside the job's timeout.
            timeout: 120,
            schema: fn(JsonSchema $schema): array => SummarySections::schema($schema),
            version: 'wrapped-narrative@1',
        );
    }
}

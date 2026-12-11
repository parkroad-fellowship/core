<?php

namespace App\AI\Prompts\Summaries;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * The shape every summary prompt asks for, which ReportSummarizer reads back.
 */
class SummarySections
{
    /**
     * @return array<string, Type>
     */
    public static function schema(JsonSchema $schema): array
    {
        return [
            'sections' => $schema
                ->array()
                ->items($schema->object([
                    'title' => $schema->string()->required(),
                    'body' => $schema->string()->description('Markdown')->required(),
                ]))
                ->required(),
        ];
    }
}

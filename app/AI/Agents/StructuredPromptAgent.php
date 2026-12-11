<?php

namespace App\AI\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\HasStructuredOutput;

/**
 * A PromptAgent whose answer must match the prompt's JSON schema.
 */
class StructuredPromptAgent extends PromptAgent implements HasStructuredOutput
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->prompt->schema === null ? [] : ($this->prompt->schema)($schema);
    }
}

<?php

namespace App\AI;

use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * A provider-neutral request to the tenant's AI model.
 */
final readonly class AIPrompt
{
    /**
     * @param  string  $feature  used to look up an optional per-feature model (setting `ai.models.{feature}`)
     * @param  (Closure(JsonSchema): array<string, Type>)|null  $schema  the structured output the model must return
     * @param  string|null  $version  recorded with stored output, so a prompt change can be traced
     */
    public function __construct(
        public string $systemPrompt,
        public string $userPrompt,
        public string $feature = 'default',
        public ?int $maxTokens = null,
        public int $timeout = 240,
        public ?Closure $schema = null,
        public ?string $version = null,
    ) {}
}

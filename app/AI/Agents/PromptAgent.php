<?php

namespace App\AI\Agents;

use App\AI\AIPrompt;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;

/**
 * Generic agent that carries one AIPrompt's instructions and token budget.
 *
 * Azure AI Foundry's v1 API rejects `max_tokens` for current OpenAI models (gpt-5 and later)
 * and expects `max_completion_tokens`, which laravel/ai's openai-compatible driver does not
 * send. With $sendsCompletionTokens the budget goes out as a provider option instead.
 */
final class PromptAgent implements Agent, HasProviderOptions
{
    use Promptable;

    public function __construct(
        private readonly AIPrompt $prompt,
        private readonly int $defaultMaxTokens,
        private readonly bool $sendsCompletionTokens = false,
    ) {}

    public function instructions(): string
    {
        return $this->prompt->systemPrompt;
    }

    /**
     * Null when the budget is sent as `max_completion_tokens`, so `max_tokens` is left out.
     */
    public function maxTokens(): ?int
    {
        return $this->sendsCompletionTokens ? null : $this->tokenBudget();
    }

    /**
     * @return array<string, int>
     */
    public function providerOptions(Lab|string $provider): array
    {
        return $this->sendsCompletionTokens ? ['max_completion_tokens' => $this->tokenBudget()] : [];
    }

    private function tokenBudget(): int
    {
        return $this->prompt->maxTokens ?? $this->defaultMaxTokens;
    }
}

<?php

namespace App\Services\AI;

use App\AI\Agents\PromptAgent;
use App\AI\Agents\StructuredPromptAgent;
use App\AI\AIPrompt;
use App\Contracts\Services\AIServiceInterface;
use App\Enums\PRFIntegration;
use App\Exceptions\AIUnavailableException;
use App\Models\AppSetting;
use App\Services\Tenancy\TenantIntegrations;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Laravel\Ai\Ai;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\StructuredAgentResponse;
use RuntimeException;

/**
 * Talks to whichever provider and model the tenant chose (App Settings → AI) through the
 * laravel/ai SDK. The tenant's own key is registered as the `tenant` provider instance.
 */
class LaravelAIService implements AIServiceInterface
{
    public const PROVIDER_INSTANCE = 'tenant';

    public function __construct(
        private readonly TenantIntegrations $integrations,
    ) {}

    public function text(AIPrompt $prompt): string
    {
        return $this->ask(PromptAgent::class, $prompt)->text;
    }

    public function structured(AIPrompt $prompt): array
    {
        if ($prompt->schema !== null) {
            $response = $this->ask(StructuredPromptAgent::class, $prompt);

            if (!$response instanceof StructuredAgentResponse || $response->structured === []) {
                throw new RuntimeException("The AI response for [{$prompt->feature}] was not structured output.");
            }

            return $response->structured;
        }

        $text = $this->text(new AIPrompt(
            systemPrompt: $prompt->systemPrompt . "\n\nRespond with valid JSON only, without markdown fences.",
            userPrompt: $prompt->userPrompt,
            feature: $prompt->feature,
            maxTokens: $prompt->maxTokens,
            timeout: $prompt->timeout,
        ));

        $decoded = json_decode(self::stripCodeFences($text), true);

        if (!is_array($decoded)) {
            throw new RuntimeException("The AI response for [{$prompt->feature}] was not valid JSON.");
        }

        return $decoded;
    }

    /**
     * Forget the cached provider so the next call picks up another tenant's credentials.
     */
    public static function forgetTenantProvider(): void
    {
        Ai::purge(self::PROVIDER_INSTANCE);
    }

    /**
     * Azure AI Foundry deployments (DeepSeek, Mistral, …) served through Azure's OpenAI v1-compatible
     * Chat Completions endpoint with an `api-key` header.
     */
    public const AZURE_FOUNDRY = 'azure-foundry';

    /**
     * @return list<string>
     */
    public static function supportedProviders(): array
    {
        return [self::AZURE_FOUNDRY, ...array_map(fn(Lab $lab) => $lab->value, Lab::cases())];
    }

    /**
     * @param  class-string<PromptAgent>  $agent
     */
    private function ask(string $agent, AIPrompt $prompt): AgentResponse
    {
        $this->integrations->require(PRFIntegration::AI);

        $this->registerTenantProvider();

        try {
            return new $agent(
                $prompt,
                (int) config('prf.ai.max_output_tokens', 16384),
                sendsCompletionTokens: config('prf.ai.provider') === self::AZURE_FOUNDRY,
            )->prompt(
                $prompt->userPrompt,
                provider: self::PROVIDER_INSTANCE,
                model: $this->modelFor($prompt->feature),
                timeout: $prompt->timeout,
            );
        } catch (RequestException $exception) {
            if ($this->isPausedByCostGuard($exception)) {
                throw new AIUnavailableException($exception);
            }

            throw $exception;
        }
    }

    /**
     * The cost guard switches public access off on PRF's own Foundry. The same refusal from a
     * tenant's own provider is a misconfiguration, not a pause.
     */
    private function isPausedByCostGuard(RequestException $exception): bool
    {
        $endpoint = config('prf.ai.endpoint');

        return (
            $exception->response->status() === 403
            && Str::contains($exception->response->body(), 'public access is disabled', ignoreCase: true)
            && is_string($endpoint)
            && parse_url($endpoint, PHP_URL_HOST) === parse_url(
                config()->string('prf.ai.platform_endpoint'),
                PHP_URL_HOST,
            )
        );
    }

    private function registerTenantProvider(): void
    {
        $provider = (string) config('prf.ai.provider');
        $endpoint = rtrim((string) config('prf.ai.endpoint'), '/');
        $key = config('prf.ai.api_key');

        $providerConfig = match (true) {
            $provider === self::AZURE_FOUNDRY => [
                'driver' => Lab::OpenAICompatible->value,
                'url' => "{$endpoint}/openai/v1",
                'headers' => ['api-key' => $key],
            ],
            Lab::tryFrom($provider) !== null => array_filter(
                [
                    ...((array) config("ai.providers.{$provider}", [])),
                    'driver' => $provider,
                    'key' => $key,
                    'url' => $endpoint !== '' ? $endpoint : null,
                ],
                fn(mixed $value) => $value !== null,
            ),
            default => throw new RuntimeException("Unsupported AI provider [{$provider}]."),
        };

        config(['ai.providers.' . self::PROVIDER_INSTANCE => $providerConfig]);

        self::forgetTenantProvider();
    }

    public function modelFor(string $feature): string
    {
        $featureModel = AppSetting::get("ai.models.{$feature}");

        return is_string($featureModel) && $featureModel !== '' ? $featureModel : (string) config('prf.ai.model');
    }

    private static function stripCodeFences(string $text): string
    {
        $trimmed = trim($text);

        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $trimmed, $matches) === 1) {
            return $matches[1];
        }

        return $trimmed;
    }
}

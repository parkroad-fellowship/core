<?php

use App\AI\Agents\PromptAgent;
use App\AI\Agents\StructuredPromptAgent;
use App\AI\AIPrompt;
use App\Contracts\Services\AIServiceInterface;
use App\Exceptions\AIUnavailableException;
use App\Exceptions\IntegrationNotConfiguredException;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    configureIntegration([
        'ai.provider' => 'azure-foundry',
        'ai.endpoint' => 'https://prf-tenant.services.ai.azure.com/',
        'ai.model' => 'DeepSeek-V3.1',
        'ai.api_key' => 'tenant-ai-key',
    ]);
});

it('generates text with the tenant\'s provider', function () {
    PromptAgent::fake(['A short summary.']);

    $text = app(AIServiceInterface::class)->text(new AIPrompt('You summarise missions.', 'Summarise this mission.'));

    expect($text)
        ->toBe('A short summary.')
        ->and(config('ai.providers.tenant'))
        ->toBe([
            'driver' => 'openai-compatible',
            'url' => 'https://prf-tenant.services.ai.azure.com/openai/v1',
            'headers' => ['api-key' => 'tenant-ai-key'],
        ]);

    PromptAgent::assertPrompted('Summarise this mission.');
});

it('decodes structured JSON responses, including fenced ones', function () {
    PromptAgent::fake(["```json\n{\"recommendations\": [{\"date\": \"2026-09-25\"}]}\n```"]);

    $result = app(AIServiceInterface::class)->structured(new AIPrompt('Return weather advice.', '{}'));

    expect($result['recommendations'][0]['date'])->toBe('2026-09-25');
});

it('supports any laravel/ai provider', function () {
    configureIntegration(['ai.provider' => 'anthropic', 'ai.endpoint' => '', 'ai.model' => 'claude-sonnet-5']);
    PromptAgent::fake(['ok']);

    app(AIServiceInterface::class)->text(new AIPrompt('system', 'user'));

    expect(config('ai.providers.tenant'))->toMatchArray(['driver' => 'anthropic', 'key' => 'tenant-ai-key']);
});

it('refuses to run when the tenant has not configured AI', function () {
    configureIntegration(['ai.api_key' => '']);

    app(AIServiceInterface::class)->text(new AIPrompt('system', 'user'));
})->throws(IntegrationNotConfiguredException::class);

it('sends the prompt schema as structured output', function () {
    StructuredPromptAgent::fake([['days' => [['date' => '2026-12-11']]]]);

    $result = app(AIServiceInterface::class)->structured(new AIPrompt('sys', 'user', schema: fn(JsonSchema $s) => [
        'days' => $s
            ->array()
            ->items($s->object(['date' => $s->string()->required()]))
            ->required(),
    ]));

    expect($result['days'][0]['date'])->toBe('2026-12-11');
    StructuredPromptAgent::assertPrompted('user');
});

function fakeForbiddenResponse(string $message): void
{
    $body = json_encode(['error' => ['code' => 'AuthenticationTypeDisabled', 'message' => $message]]);

    PromptAgent::fake(fn() => throw new RequestException(new Response(new Psr7Response(403, [], (string) $body))));
}

it('reports AI as paused when Foundry refuses public access', function () {
    configureIntegration(['ai.endpoint' => 'https://prf-core-foundry.services.ai.azure.com/']);
    fakeForbiddenResponse('Public access is disabled. Please configure private endpoint.');

    app(AIServiceInterface::class)->text(new AIPrompt('s', 'u'));
})->throws(AIUnavailableException::class);

it('does not report a tenant\'s own provider as paused', function () {
    fakeForbiddenResponse('Public access is disabled. Please configure private endpoint.');

    app(AIServiceInterface::class)->text(new AIPrompt('s', 'u'));
})->throws(RequestException::class);

it('does not report other refusals from Foundry as paused', function () {
    configureIntegration(['ai.endpoint' => 'https://prf-core-foundry.services.ai.azure.com/']);
    fakeForbiddenResponse('Principal does not have access.');

    app(AIServiceInterface::class)->text(new AIPrompt('s', 'u'));
})->throws(RequestException::class);

it('reports AI as paused for a real 403 from Foundry', function () {
    Http::fake([
        '*' => Http::response(['error' => [
            'message' => 'Public access is disabled. Please configure private endpoint.',
        ]], 403),
    ]);
    configureIntegration(['ai.endpoint' => 'https://prf-core-foundry.services.ai.azure.com/']);

    app(AIServiceInterface::class)->text(new AIPrompt('s', 'u'));
})->throws(AIUnavailableException::class);

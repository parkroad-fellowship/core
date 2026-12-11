<?php

use App\AI\Agents\PromptAgent;
use App\Contracts\Services\AIServiceInterface;
use App\Exceptions\AIUnavailableException;
use App\Jobs\Mission\SendToSocialMediaJob;
use App\Models\Mission;
use App\Models\MissionSocialMediaPost;
use Illuminate\Support\Facades\Http;

it('keeps the post ready to retry when AI is paused', function () {
    Http::preventStrayRequests();
    Http::fake(['media.test/*' => Http::response()]);
    $mission = Mission::factory()->create();
    $post = MissionSocialMediaPost::create([
        'mission_id' => $mission->id,
        'status' => 'video_created',
        'video_url' => 'https://media.test/recap.mp4',
    ]);
    configureIntegration([
        'ai.provider' => 'azure-foundry',
        'ai.endpoint' => 'https://prf-tenant.services.ai.azure.com',
        'ai.model' => 'gpt-5.4-mini',
        'ai.api_key' => 'tenant-ai-key',
    ]);
    PromptAgent::fake(fn() => throw new AIUnavailableException());
    // The job only runs in production.
    app()->instance('env', 'production');

    expect(fn() => new SendToSocialMediaJob($mission->id)->handle(app(AIServiceInterface::class)))
        ->toThrow(AIUnavailableException::class)
        ->and($post->fresh()->status)
        ->toBe('video_created');
});

<?php

use App\AI\Agents\StructuredPromptAgent;
use App\AI\AIPrompt;
use App\Contracts\HasAISummaryContext;
use App\Contracts\Services\AIServiceInterface;
use App\Enums\PRFMorphType;
use App\Enums\PRFProcessingStatus;
use App\Enums\PRFReportSummaryKind;
use App\Events\ReportSummary\ReportSummaryCompleted;
use App\Exceptions\AIUnavailableException;
use App\Exceptions\IntegrationNotConfiguredException;
use App\Jobs\ReportSummary\CreateJob;
use App\Jobs\ReportSummary\GenerateJob;
use App\Models\Mission;
use App\Models\ReportSummary;
use App\Services\AI\ReportSummarizer;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Http::preventStrayRequests();
    Event::fake([ReportSummaryCompleted::class]);

    configureIntegration([
        'ai.provider' => 'azure-foundry',
        'ai.endpoint' => 'https://prf-tenant.services.ai.azure.com',
        'ai.model' => 'gpt-5.4-mini',
        'ai.api_key' => 'tenant-ai-key',
    ]);
});

function summaryOfStub(array $attributes = []): ReportSummary
{
    return ReportSummary::factory()
        ->create($attributes)
        ->setRelation('summarizable', new class extends Model implements HasAISummaryContext {
            public function summaryContext(PRFReportSummaryKind $kind): array
            {
                return ['souls' => 3];
            }

            public function summaryPrompt(PRFReportSummaryKind $kind, array $context): AIPrompt
            {
                return new AIPrompt(
                    'summarise',
                    (string) json_encode($context),
                    feature: $kind->feature(),
                    schema: fn(JsonSchema $schema): array => ['sections' => $schema->array()->required()],
                    version: 'stub@1',
                );
            }
        });
}

it('completes a summary from structured sections', function () {
    StructuredPromptAgent::fake([[
        'sections' => [
            ['title' => 'Overview', 'body' => 'It went well.'],
            ['title' => 'Next Steps', 'body' => 'Follow up.'],
        ],
    ]]);

    $summary = app(ReportSummarizer::class)->summarize(summaryOfStub(), app(AIServiceInterface::class))->fresh();

    expect($summary->status)
        ->toBe(PRFProcessingStatus::COMPLETED)
        ->and($summary->content)
        ->toBe("## Overview\n\nIt went well.\n\n## Next Steps\n\nFollow up.")
        ->and($summary->sections)
        ->toHaveCount(2)
        ->and($summary->model)
        ->toBe('gpt-5.4-mini')
        ->and($summary->prompt_version)
        ->toBe('stub@1');
    Event::assertDispatched(ReportSummaryCompleted::class);
});

it('marks the summary failed and rethrows on a provider error', function () {
    StructuredPromptAgent::fake(fn() => throw new RuntimeException('provider down'));
    $summary = summaryOfStub();

    expect(fn() => app(ReportSummarizer::class)->summarize($summary, app(AIServiceInterface::class)))
        ->toThrow(RuntimeException::class, 'provider down')
        ->and($summary->fresh()->status)
        ->toBe(PRFProcessingStatus::FAILED)
        ->and($summary->fresh()->error)
        ->toBe('provider down');
    Event::assertNotDispatched(ReportSummaryCompleted::class);
});

it('never completes a summary without content', function (array $response) {
    StructuredPromptAgent::fake([$response]);
    $summary = summaryOfStub();

    expect(fn() => app(ReportSummarizer::class)->summarize($summary, app(AIServiceInterface::class)))
        ->toThrow(RuntimeException::class)
        ->and($summary->fresh()->status)
        ->toBe(PRFProcessingStatus::FAILED);
})->with([
    'no sections' => [['sections' => []]],
    'wrong key' => [['summary' => 'text']],
    'blank section' => [['sections' => [['title' => 'Overview', 'body' => '']]]],
]);

it('leaves the summary pending while AI is paused', function () {
    $this->travelTo('2026-12-10 16:00:00 UTC');
    StructuredPromptAgent::fake(fn() => throw new AIUnavailableException());
    $summary = summaryOfStub();

    expect(fn() => app(ReportSummarizer::class)->summarize($summary, app(AIServiceInterface::class)))
        ->toThrow(AIUnavailableException::class)
        ->and($summary->fresh()->status)
        ->toBe(PRFProcessingStatus::PENDING)
        ->and($summary->fresh()->error)
        ->toContain('2027-01-01');
});

it('is unique per summarizable and kind', function () {
    $mission = Mission::factory()->create();
    [$first, $second] = ReportSummary::factory()->count(2)->for($mission, 'summarizable')->create();

    expect(new GenerateJob($first)->uniqueId())->toBe(new GenerateJob($second)->uniqueId());
});

it('returns the summary already in progress instead of creating another', function () {
    Queue::fake();
    $mission = Mission::factory()->create();
    $data = [
        'summarizable_type' => PRFMorphType::MISSION->value,
        'summarizable_ulid' => $mission->ulid,
        'kind' => PRFReportSummaryKind::MISSION_EXECUTIVE->value,
    ];

    $first = CreateJob::dispatchSync($data);
    $second = CreateJob::dispatchSync($data);

    expect($second->id)
        ->toBe($first->id)
        ->and($first->fresh()->status)
        ->toBe(PRFProcessingStatus::PENDING)
        ->and($first->fresh()->summarizable->is($mission))
        ->toBeTrue();
    Queue::assertPushed(GenerateJob::class, 1);
});

it('marks an unfinished summary failed when the job gives up', function (
    PRFProcessingStatus $before,
    PRFProcessingStatus $after,
) {
    $summary = ReportSummary::factory()->create(['status' => $before]);

    new GenerateJob($summary)->failed(new RuntimeException('gave up'));

    expect($summary->fresh()->status)->toBe($after);
})->with([
    'pending' => [PRFProcessingStatus::PENDING, PRFProcessingStatus::FAILED],
    'processing' => [PRFProcessingStatus::PROCESSING, PRFProcessingStatus::FAILED],
    'completed' => [PRFProcessingStatus::COMPLETED, PRFProcessingStatus::COMPLETED],
]);

it('stays the one summary in progress between retries', function () {
    Queue::fake();
    StructuredPromptAgent::fake(fn() => throw new RuntimeException('provider down'));
    $data = [
        'summarizable_type' => PRFMorphType::MISSION->value,
        'summarizable_ulid' => Mission::factory()->create()->ulid,
        'kind' => PRFReportSummaryKind::MISSION_EXECUTIVE->value,
    ];
    $summary = CreateJob::dispatchSync($data);

    expect(fn() => new GenerateJob($summary)->handle(app(ReportSummarizer::class), app(AIServiceInterface::class)))
        ->toThrow(RuntimeException::class)
        ->and($summary->fresh()->status)
        ->toBe(PRFProcessingStatus::PENDING)
        ->and($summary->fresh()->error)
        ->toBe('provider down')
        ->and(CreateJob::dispatchSync($data)->id)
        ->toBe($summary->id);
});

it('fails the summary when the tenant has no AI configured', function () {
    configureIntegration(['ai.api_key' => '']);
    Queue::fake();
    $summary = ReportSummary::factory()->create();

    expect(fn() => new GenerateJob($summary)->handle(app(ReportSummarizer::class), app(AIServiceInterface::class)))
        ->toThrow(IntegrationNotConfiguredException::class)
        ->and($summary->fresh()->status)
        ->toBe(PRFProcessingStatus::FAILED);
});

it('does not create a summary while another request for the same record is creating one', function () {
    Queue::fake();
    Sleep::fake(syncWithCarbon: true);
    $mission = Mission::factory()->create();
    Cache::lock("report-summary:{$mission->getMorphClass()}:{$mission->id}:1", 60)->get();

    expect(fn() => CreateJob::dispatchSync([
        'summarizable_type' => PRFMorphType::MISSION->value,
        'summarizable_ulid' => $mission->ulid,
        'kind' => PRFReportSummaryKind::MISSION_EXECUTIVE->value,
    ]))
        ->toThrow(LockTimeoutException::class)
        ->and(ReportSummary::query()->count())
        ->toBe(0);
});

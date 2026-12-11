<?php

use App\AI\Agents\StructuredPromptAgent;
use App\Contracts\Services\AIServiceInterface;
use App\Enums\PRFMorphType;
use App\Enums\PRFProcessingStatus;
use App\Enums\PRFReportSummaryKind;
use App\Enums\PRFTranscriptionStatus;
use App\Events\Transcript\TranscriptSucceeded;
use App\Jobs\ReportSummary\GenerateJob;
use App\Listeners\Transcript\SummarizeSucceededTranscript;
use App\Models\ReportSummary;
use App\Models\Transcript;
use App\Services\AI\Context\TranscriptSummaryContext;
use App\Services\AI\ReportSummarizer;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    new RolesAndPermissionsSeeder()->run();
    Storage::fake(config()->string('media-library.disk_name'));
    Queue::fake();
});

function succeedTranscript(string $content): Transcript
{
    $transcript = Transcript::factory()->create();
    $transcript->update(['status' => PRFTranscriptionStatus::SUCCEEDED, 'transcription_content' => $content]);

    return $transcript;
}

it('summarizes a transcript when it succeeds', function () {
    $transcript = succeedTranscript('Speaker 1: We read John 3.');

    new SummarizeSucceededTranscript()->handle(new TranscriptSucceeded($transcript));

    $summary = ReportSummary::query()->sole();
    expect($summary->kind)
        ->toBe(PRFReportSummaryKind::TRANSCRIPT)
        ->and($summary->summarizable_id)
        ->toBe($transcript->id);
    Queue::assertPushed(GenerateJob::class);
});

it('does not summarize an empty transcript', function () {
    $transcript = succeedTranscript('');

    new SummarizeSucceededTranscript()->handle(new TranscriptSucceeded($transcript));

    expect(ReportSummary::query()->count())->toBe(0);
});

it('cuts very long transcripts and says so', function () {
    $transcript = succeedTranscript(str_repeat('a', 250_000));

    $context = TranscriptSummaryContext::for($transcript);

    expect(strlen($context['transcript']))->toBe(200_000)->and($context['truncated'])->toBeTrue();
});

it('writes a recording summary from the transcript', function () {
    configureIntegration([
        'ai.provider' => 'azure-foundry',
        'ai.endpoint' => 'https://prf-tenant.services.ai.azure.com',
        'ai.model' => 'gpt-5.4-mini',
        'ai.api_key' => 'tenant-ai-key',
    ]);
    StructuredPromptAgent::fake([[
        'sections' => collect([
            'Summary',
            'Key points',
            'Scripture and themes',
            'Questions and follow-up',
        ])->map(fn(string $title): array => ['title' => $title, 'body' => 'Noted.'])->all(),
    ]]);
    $transcript = succeedTranscript('Speaker 1: We read John 3 together.');
    new SummarizeSucceededTranscript()->handle(new TranscriptSucceeded($transcript));

    app(ReportSummarizer::class)->summarize(ReportSummary::query()->sole(), app(AIServiceInterface::class));

    $summary = $transcript->latestReportSummary()->sole();
    expect($summary->status)
        ->toBe(PRFProcessingStatus::COMPLETED)
        ->and($summary->prompt_version)
        ->toBe('transcript-summary@1')
        ->and($summary->sections)
        ->toHaveCount(4);
    StructuredPromptAgent::assertPrompted(fn($prompt) => Str::contains($prompt->prompt, 'We read John 3 together.'));
});

it('shows the latest summary on the transcript', function () {
    $transcript = succeedTranscript('Speaker 1: Hello.');
    ReportSummary::factory()->create([
        'summarizable_type' => PRFMorphType::TRANSCRIPT->value,
        'summarizable_id' => $transcript->id,
        'kind' => PRFReportSummaryKind::TRANSCRIPT,
        'status' => PRFProcessingStatus::COMPLETED,
        'content' => 'A short summary.',
    ]);

    actingAsTenantUser()
        ->getJson(route('api.transcripts.show', ['ulid' => $transcript->ulid, 'include' => 'latestReportSummary']))
        ->assertOk()
        ->assertJsonPath('data.latest_summary.content', 'A short summary.');
});

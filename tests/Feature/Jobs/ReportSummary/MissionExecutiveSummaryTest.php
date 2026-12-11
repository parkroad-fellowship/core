<?php

use App\AI\Agents\StructuredPromptAgent;
use App\Enums\PRFInstitutionType;
use App\Enums\PRFProcessingStatus;
use App\Enums\PRFReportSummaryKind;
use App\Enums\PRFSoulDecisionType;
use App\Events\Mission\MissionServiced;
use App\Jobs\ReportSummary\GenerateJob;
use App\Models\Mission;
use App\Models\ReportSummary;
use App\Models\School;
use App\Models\Soul;
use App\Services\AI\Context\MissionSummaryContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Http::preventStrayRequests();

    configureIntegration([
        'ai.provider' => 'azure-foundry',
        'ai.endpoint' => 'https://prf-tenant.services.ai.azure.com',
        'ai.model' => 'gpt-5.4-mini',
        'ai.api_key' => 'tenant-ai-key',
    ]);
});

it('summarizes a serviced mission into the executive summary', function () {
    StructuredPromptAgent::fake([[
        'sections' => [['title' => 'Constitutional Purpose', 'body' => 'Gospel preached.']],
    ]]);
    $mission = Mission::factory()->create();

    MissionServiced::dispatch($mission);

    expect(ReportSummary::query()->sole()->kind)
        ->toBe(PRFReportSummaryKind::MISSION_EXECUTIVE)
        ->and($mission->fresh()->executive_summary)
        ->toContain('Constitutional Purpose');
    StructuredPromptAgent::assertPrompted(fn($prompt) => str_contains(
        $prompt->agent->instructions(),
        'Senior Mission Strategist',
    ));
});

it('keeps the previous executive summary when generation fails', function () {
    StructuredPromptAgent::fake(fn() => throw new RuntimeException('provider down'));
    $mission = Mission::factory()->create(['executive_summary' => 'Last good summary']);

    expect(fn() => MissionServiced::dispatch($mission))
        ->toThrow(RuntimeException::class)
        ->and($mission->fresh()->executive_summary)
        ->toBe('Last good summary')
        ->and(ReportSummary::query()->sole()->status)
        ->toBe(PRFProcessingStatus::FAILED);
});

it('includes school history in the context', function () {
    $school = School::factory()->create();
    Mission::factory()->create(['school_id' => $school->id]);
    $mission = Mission::factory()->create(['school_id' => $school->id]);

    expect(MissionSummaryContext::for($mission)['school_history']['previous_missions'])->toBe(1);
});

it('queues a summary from the API', function () {
    Queue::fake();
    $mission = Mission::factory()->create();

    actingAsTenantUser()->postJson(route('api.missions.generate-summary', $mission->ulid))->assertOk();

    expect(ReportSummary::query()->sole()->requested_by)->not->toBeNull();
    Queue::assertPushed(GenerateJob::class, 1);
});

it('queues summaries for past missions inside each tenant', function (string $command) {
    Queue::fake();
    Mission::factory()->create(['status' => App\States\Mission\Serviced::class]);
    $tenant = tenant();
    tenancy()->end();

    $this->artisan($command)->assertSuccessful();

    initTenancy($tenant);
    expect(ReportSummary::query()->count())->toBe(1);
    Queue::assertPushed(GenerateJob::class, 1);
})->with(['prf:missions:generate-executive-summaries', 'prf:missions:regenerate-executive-summary']);

it('counts souls by decision without naming them', function () {
    $mission = Mission::factory()->create(['school_id' => School::factory()->create(['institution_type' => 1])->id]);
    Soul::factory()->create([
        'mission_id' => $mission->id,
        'full_name' => 'Achieng Wanjiru',
        'decision_type' => PRFSoulDecisionType::SALVATION,
    ]);

    $context = MissionSummaryContext::for($mission);

    expect($context['souls_by_decision']['by_decision'])
        ->toBe([PRFSoulDecisionType::SALVATION->getLabel() => 1])
        ->and($context['mission']['school']['institution_type'])
        ->toBe(PRFInstitutionType::from(1)->getLabel())
        ->and((string) json_encode($context))
        ->not->toContain('Achieng');
});

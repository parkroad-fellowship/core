<?php

use App\Enums\PRFMorphType;
use App\Enums\PRFProcessingStatus;
use App\Enums\PRFReportSummaryKind;
use App\Jobs\ReportSummary\GenerateJob;
use App\Models\FinancialReport;
use App\Models\Mission;
use App\Models\ReportSummary;
use App\Models\Transcript;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();

    configureIntegration([
        'ai.provider' => 'azure-foundry',
        'ai.endpoint' => 'https://prf-tenant.services.ai.azure.com',
        'ai.model' => 'gpt-5.4-mini',
        'ai.api_key' => 'tenant-ai-key',
    ]);
});

/** @return array<string, mixed> */
function missionSummaryPayload(array $overrides = []): array
{
    return [
        'summarizable_type' => 'mission',
        'summarizable_ulid' => Mission::factory()->create()->ulid,
        'kind' => PRFReportSummaryKind::MISSION_EXECUTIVE->value,
        ...$overrides,
    ];
}

function financeSummary(): ReportSummary
{
    return ReportSummary::factory()->create([
        'summarizable_type' => PRFMorphType::FINANCIAL_REPORT->value,
        'summarizable_id' => FinancialReport::factory()->create()->id,
        'kind' => PRFReportSummaryKind::FINANCE_NARRATIVE,
    ]);
}

describe('index', function () {
    it('lists summaries', function () {
        ReportSummary::factory()->count(2)->create();

        actingAsTenantUser()
            ->getJson(route('api.report-summaries.index'))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure(['data' => ['*' => ['entity', 'ulid', 'kind', 'status']]]);
    });

    it('forbids users without permission', function () {
        actingAsTenantUser([])->getJson(route('api.report-summaries.index'))->assertForbidden();
    });

    it('hides summaries of records the user cannot open', function () {
        $mission = ReportSummary::factory()->create();
        financeSummary();

        actingAsTenantUser(['missions secretary'])
            ->getJson(route('api.report-summaries.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $mission->ulid);
    });
});

describe('store', function () {
    it('creates a pending summary for a mission', function () {
        actingAsTenantUser()
            ->postJson(route('api.report-summaries.store'), missionSummaryPayload())
            ->assertCreated()
            ->assertJsonPath('data.entity', 'report-summary')
            ->assertJsonPath('data.status', PRFProcessingStatus::PENDING->value)
            ->assertJsonMissingPath('data.error')
            ->assertJsonMissingPath('data.usage');

        expect(ReportSummary::query()->sole()->requested_by)->not->toBeNull();
        Queue::assertPushed(GenerateJob::class, 1);
    });

    it('creates a pending summary for a transcript', function () {
        Storage::fake(config()->string('media-library.disk_name'));
        new RolesAndPermissionsSeeder()->run();
        $transcript = Transcript::factory()->succeeded()->create();

        actingAsTenantUser()->postJson(route('api.report-summaries.store'), [
            'summarizable_type' => 'transcript',
            'summarizable_ulid' => $transcript->ulid,
            'kind' => PRFReportSummaryKind::TRANSCRIPT->value,
        ])->assertCreated();
    });

    it('validates input', function (array $overrides, string $field) {
        actingAsTenantUser()
            ->postJson(
                route('api.report-summaries.store'),
                array_filter(missionSummaryPayload($overrides), fn($value) => $value !== null),
            )
            ->assertJsonValidationErrors($field);
    })->with([
        'missing kind' => [['kind' => null], 'kind'],
        'kind of another type' => [['kind' => PRFReportSummaryKind::EVENT_REPORT->value], 'kind'],
        'unknown type' => [['summarizable_type' => 'member'], 'summarizable_type'],
        'unknown ulid' => [['summarizable_ulid' => 'nope'], 'summarizable_ulid'],
    ]);

    it('forbids a summary of a record the user cannot open', function () {
        actingAsTenantUser(['missions secretary'])->postJson(route('api.report-summaries.store'), [
            'summarizable_type' => 'financial-report',
            'summarizable_ulid' => FinancialReport::factory()->create()->ulid,
            'kind' => PRFReportSummaryKind::FINANCE_NARRATIVE->value,
        ])->assertForbidden();
    });

    it('refuses when the tenant has no AI configured', function () {
        configureIntegration(['ai.api_key' => '']);

        actingAsTenantUser()
            ->postJson(route('api.report-summaries.store'), missionSummaryPayload())
            ->assertUnprocessable()
            ->assertJsonPath('integration', 'AI');

        expect(ReportSummary::query()->count())->toBe(0);
    });
});

describe('show', function () {
    it('returns a summary by ulid', function () {
        $summary = ReportSummary::factory()->create();

        actingAsTenantUser()
            ->getJson(route('api.report-summaries.show', $summary->ulid))
            ->assertOk()
            ->assertJsonPath('data.ulid', $summary->ulid);
    });

    it('returns 404 for an unknown ulid', function () {
        actingAsTenantUser()->getJson(route('api.report-summaries.show', 'nope'))->assertNotFound();
    });

    it('forbids the narrative of a finance report the user cannot open', function () {
        actingAsTenantUser(['missions secretary'])->getJson(route(
            'api.report-summaries.show',
            financeSummary()->ulid,
        ))->assertForbidden();
    });

    it('lets an office role open a summary of a record it can open', function () {
        $summary = ReportSummary::factory()->create();

        actingAsTenantUser(['missions secretary'])->getJson(route(
            'api.report-summaries.show',
            $summary->ulid,
        ))->assertOk();
    });

    it('does not show another tenant\'s summaries', function () {
        $mine = createOrGetTenant();
        $theirs = createTenant();
        tenantUser($theirs);
        $summary = ReportSummary::factory()->create();
        initTenancy($mine);

        actingAsTenantUser()->getJson(route('api.report-summaries.show', $summary->ulid))->assertNotFound();
    });
});

describe('included on its record', function () {
    it('includes the latest summary on a mission', function () {
        $mission = Mission::factory()->create();
        ReportSummary::factory()->create(['summarizable_id' => $mission->id]);
        $latest = ReportSummary::factory()->create(['summarizable_id' => $mission->id]);

        actingAsTenantUser()
            ->getJson(route('api.missions.show', ['ulid' => $mission->ulid, 'include' => 'latestReportSummary']))
            ->assertOk()
            ->assertJsonPath('data.summary.entity', 'report-summary')
            ->assertJsonPath('data.summary.ulid', $latest->ulid);
    });

    it('leaves the summary out for members', function () {
        $mission = Mission::factory()->create();
        ReportSummary::factory()->create(['summarizable_id' => $mission->id]);

        actingAsTenantUser(['member'])
            ->getJson(route('api.missions.show', ['ulid' => $mission->ulid, 'include' => 'latestReportSummary']))
            ->assertOk()
            ->assertJsonMissingPath('data.summary');
    });
});

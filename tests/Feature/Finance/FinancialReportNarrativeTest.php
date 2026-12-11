<?php

use App\AI\Agents\StructuredPromptAgent;
use App\Enums\PRFFinancialAccountType;
use App\Enums\PRFFinancialReportType;
use App\Enums\PRFMorphType;
use App\Enums\PRFProcessingStatus;
use App\Enums\PRFReportSummaryKind;
use App\Jobs\FinancialReport\CreateJob;
use App\Jobs\FinancialReport\GenerateJob as GenerateReportJob;
use App\Jobs\LedgerEntry\CreateJob as CreateLedgerEntryJob;
use App\Jobs\ReportSummary\GenerateJob as GenerateSummaryJob;
use App\Models\FinancialReport;
use App\Models\Member;
use App\Models\ReportSummary;
use App\Models\User;
use App\Notifications\FinancialReport\FinancialReportReadyNotification;
use App\Services\AI\Context\FinanceSummaryContext;
use App\Services\Finance\ChartOfAccounts;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Http::preventStrayRequests();
    fakePDFRendering();
    Notification::fake();

    configureIntegration([
        'ai.provider' => 'azure-foundry',
        'ai.endpoint' => 'https://prf-tenant.services.ai.azure.com',
        'ai.model' => 'gpt-5.4-mini',
        'ai.api_key' => 'tenant-ai-key',
    ]);
});

function narratedImpactReport(User $requester): FinancialReport
{
    return CreateJob::dispatchSync([
        'type' => PRFFinancialReportType::IMPACT_SUMMARY->value,
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
        'requested_by' => $requester->id,
    ])->fresh();
}

function mailLines(FinancialReportReadyNotification $notification, User $user): string
{
    return implode("\n", array_map(strval(...), $notification->toMail($user)->introLines));
}

it('adds the AI narrative to the report email', function () {
    StructuredPromptAgent::fake([['sections' => [['title' => 'Summary', 'body' => 'Giving held steady.']]]]);
    $user = User::factory()->create();

    $report = narratedImpactReport($user);

    expect(ReportSummary::query()->sole())
        ->kind->toBe(PRFReportSummaryKind::FINANCE_NARRATIVE)
        ->status->toBe(PRFProcessingStatus::COMPLETED)
        ->summarizable_id->toBe($report->id);
    Notification::assertSentTo($user, FinancialReportReadyNotification::class, fn($notification) => str_contains(
        mailLines($notification, $user),
        'Giving held steady.',
    ));
});

it('emails the report without a narrative when AI fails', function () {
    StructuredPromptAgent::fake(fn() => throw new RuntimeException('provider down'));
    $user = User::factory()->create();

    $report = narratedImpactReport($user);

    expect($report->status)
        ->toBe(PRFProcessingStatus::COMPLETED)
        ->and(ReportSummary::query()->sole()->status)
        ->toBe(PRFProcessingStatus::FAILED);
    Notification::assertSentTo(
        $user,
        FinancialReportReadyNotification::class,
        fn($notification) => $notification->narrative === null,
    );
});

it('does not ask for a narrative when the tenant has no AI', function () {
    configureIntegration(['ai.api_key' => '']);
    StructuredPromptAgent::fake()->preventStrayPrompts();

    $report = narratedImpactReport(User::factory()->create());

    expect($report->status)->toBe(PRFProcessingStatus::COMPLETED)->and(ReportSummary::query()->count())->toBe(0);
});

it('keeps names out of the finance context', function () {
    StructuredPromptAgent::fake([['sections' => [['title' => 'Summary', 'body' => 'Fine.']]]]);
    $member = Member::factory()->create(['first_name' => 'Wanjiru', 'last_name' => 'Kamau']);
    $chart = app(ChartOfAccounts::class);
    CreateLedgerEntryJob::dispatchSync([
        'financial_account_ulid' => $chart->account(PRFFinancialAccountType::PAYBILL)->ulid,
        'ledger_category_ulid' => $chart->category('income.tithe_and_offering')->ulid,
        'member_ulid' => $member->ulid,
        'amount' => 4_321,
        'transacted_on' => '2026-02-10',
        'counterparty' => 'Wanjiru Kamau',
    ]);

    $context = (string) json_encode(FinanceSummaryContext::for(narratedImpactReport(User::factory()->create())));

    expect($context)->toContain('4321')->not->toContain('Wanjiru')->not->toContain('Kamau');
});

it('leaves a narrative someone queued through the API alone', function () {
    StructuredPromptAgent::fake([['sections' => [['title' => 'Summary', 'body' => 'Fine.']]]]);
    Queue::fake([GenerateSummaryJob::class]);
    $report = FinancialReport::factory()->create(['type' => PRFFinancialReportType::IMPACT_SUMMARY]);
    $queued = ReportSummary::factory()->create([
        'summarizable_type' => PRFMorphType::FINANCIAL_REPORT->value,
        'summarizable_id' => $report->id,
        'kind' => PRFReportSummaryKind::FINANCE_NARRATIVE,
    ]);

    app()->call([new GenerateReportJob($report), 'handle']);

    expect($queued->fresh()->status)
        ->toBe(PRFProcessingStatus::PENDING)
        ->and(ReportSummary::query()->where('status', PRFProcessingStatus::COMPLETED)->count())
        ->toBe(1);
});

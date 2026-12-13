<?php

namespace App\Jobs\FinancialReport;

use App\Contracts\Services\AIServiceInterface;
use App\Enums\PRFFinancialReportType;
use App\Enums\PRFIntegration;
use App\Enums\PRFMorphType;
use App\Enums\PRFProcessingStatus;
use App\Enums\PRFReportSummaryKind;
use App\Enums\PRFResponsibleDesk;
use App\Exports\Finance\CashbookExport;
use App\Exports\Finance\IncomeDistributionExport;
use App\Exports\Finance\MonthlyAccountabilityExport;
use App\Helpers\Utils;
use App\Models\FinancialReport;
use App\Models\Member;
use App\Models\ReportSummary;
use App\Notifications\FinancialReport\FinancialReportFailedNotification;
use App\Notifications\FinancialReport\FinancialReportReadyNotification;
use App\Services\AI\ReportSummarizer;
use App\Services\Finance\ImpactSummaryService;
use App\Services\Tenancy\TenantIntegrations;
use App\Settings\TenantSettings;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

use function Spatie\LaravelPdf\Support\pdf;

#[Queue('long')]
#[Tries(2)]
#[Timeout(480)]
class GenerateJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    /**
     * Summaries up to this one belong to an earlier run. Set when the job is queued, so a
     * regeneration writes a fresh narrative while a retry reuses the one it already paid for.
     */
    public int $narrativeAfter = 0;

    public function __construct(
        public FinancialReport $report,
    ) {
        $this->narrativeAfter = (int) $report->reportSummaries()->max('id');
    }

    public function uniqueId(): string
    {
        return $this->report->ulid;
    }

    public function handle(
        ImpactSummaryService $impact,
        ReportSummarizer $summarizer,
        AIServiceInterface $ai,
        TenantIntegrations $integrations,
    ): void {
        $report = $this->report;
        $report->update(['status' => PRFProcessingStatus::PROCESSING, 'error' => null]);

        $from = $report->period_start->copy()->startOfDay();
        $to = $report->period_end->copy()->endOfDay();
        $organisation = TenantSettings::fromCurrentTenant()->organizationName;

        $narrative = $integrations->isConfigured(PRFIntegration::AI) ? $this->narrative($summarizer, $ai) : null;

        $contents = match ($report->type) {
            PRFFinancialReportType::CASHBOOK => Excel::raw(
                new CashbookExport($from, $to, $organisation),
                ExcelFormat::XLSX,
            ),
            PRFFinancialReportType::MONTHLY_ACCOUNTABILITY => Excel::raw(
                new MonthlyAccountabilityExport($from, $to),
                ExcelFormat::XLSX,
            ),
            PRFFinancialReportType::INCOME_DISTRIBUTION => Excel::raw(
                new IncomeDistributionExport($from, $to, $organisation),
                ExcelFormat::XLSX,
            ),
            PRFFinancialReportType::IMPACT_SUMMARY => pdf()
                ->view('prf.finance.impact-summary-pdf', [
                    'impact' => $impact->for($from, $to),
                    'organisation' => $organisation,
                    'narrative' => $narrative,
                ])
                ->generatePdfContent(),
        };

        $path = $report->storagePath();
        FinancialReport::disk()->put($path, $contents);

        $report->update(['status' => PRFProcessingStatus::COMPLETED, 'file_path' => $path, 'completed_at' => now()]);

        // Scheduled reports have no requester: they go to the treasurer and chair desks, as panel
        // users where the desk member has an account (so they see it in-app), otherwise by email.
        $recipients = $report->requestedBy !== null
            ? collect([$report->requestedBy])
            : Utils::deskRecipients(PRFResponsibleDesk::TREASURER_DESK)
                ->merge(Utils::deskRecipients(PRFResponsibleDesk::CHAIRPERSON))
                ->map(fn(object $recipient): object => $recipient instanceof Member && $recipient->user !== null
                    ? $recipient->user
                    : $recipient)
                ->unique(fn(object $recipient): string => $recipient instanceof Model
                    ? $recipient::class . ':' . $recipient->getKey()
                    : spl_object_hash($recipient));

        Notification::send($recipients, new FinancialReportReadyNotification($report, narrative: $narrative));
    }

    /**
     * The AI text that accompanies the report. It is a nice-to-have: the report goes out without it
     * when anything goes wrong, and nothing retries it.
     */
    private function narrative(ReportSummarizer $summarizer, AIServiceInterface $ai): ?string
    {
        $attributes = [
            'summarizable_type' => PRFMorphType::FINANCIAL_REPORT->value,
            'summarizable_id' => $this->report->id,
            'kind' => PRFReportSummaryKind::FINANCE_NARRATIVE->value,
        ];

        // A retry of this job must not pay for the same narrative twice.
        $written = ReportSummary::query()
            ->where($attributes)
            ->where('status', PRFProcessingStatus::COMPLETED)
            ->where('id', '>', $this->narrativeAfter)
            ->latest('id')
            ->first();

        if ($written !== null) {
            return $written->content;
        }

        // Always a row of its own: an unfinished one belongs to whoever queued it.
        $summary = null;

        try {
            $summary = ReportSummary::create([
                ...$attributes,
                'status' => PRFProcessingStatus::PENDING,
                'requested_by' => $this->report->requested_by,
            ]);

            return $summarizer->summarize($summary, $ai)->content;
        } catch (Throwable $exception) {
            // A paused summary is left pending by the summarizer; here it will never be picked up.
            $summary?->update(['status' => PRFProcessingStatus::FAILED]);

            Log::warning('Finance narrative skipped', [
                'report' => $this->report->ulid,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    public function failed(Throwable $exception): void
    {
        $this->report->update(['status' => PRFProcessingStatus::FAILED, 'error' => $exception->getMessage()]);

        Log::error('Financial report failed', ['report' => $this->report->ulid, 'error' => $exception->getMessage()]);

        $this->report->requestedBy?->notify(new FinancialReportFailedNotification($this->report));
    }
}

<?php

namespace App\Jobs\MissionWrapped;

use App\Contracts\Services\AIServiceInterface;
use App\Enums\PRFIntegration;
use App\Enums\PRFMorphType;
use App\Enums\PRFProcessingStatus;
use App\Enums\PRFReportSummaryKind;
use App\Models\MissionWrapped;
use App\Models\ReportSummary;
use App\Services\AI\ReportSummarizer;
use App\Services\Tenancy\TenantIntegrations;
use App\Services\Wrapped\WrappedStats;
use App\Settings\TenantSettings;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

use function Spatie\LaravelPdf\Support\pdf;

#[Queue('long')]
#[Tries(2)]
#[Timeout(300)]
class GenerateJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public function __construct(
        public MissionWrapped $wrapped,
    ) {}

    public function uniqueId(): string
    {
        return $this->wrapped->ulid;
    }

    public function handle(
        WrappedStats $stats,
        ReportSummarizer $summarizer,
        AIServiceInterface $ai,
        TenantIntegrations $integrations,
    ): void {
        $wrapped = $this->wrapped;

        // A completed version is frozen, and a deleted one has nobody left to read it.
        if ($wrapped->status === PRFProcessingStatus::COMPLETED || $wrapped->trashed()) {
            return;
        }

        $wrapped->update(['status' => PRFProcessingStatus::PROCESSING, 'error' => null]);

        // Computed once per version: a retry reuses the narrative written from these figures, so they must not move.
        if ($wrapped->data === null) {
            $member = $wrapped->member ?? throw new RuntimeException('The member of this Wrapped no longer exists.');

            // Saved first: the narrative is written from the stored figures.
            $wrapped->update(['data' => $stats->for($member, $wrapped->year)->toArray()]);
        }

        $narrative = $wrapped->with_narrative && $integrations->isConfigured(PRFIntegration::AI)
            ? $this->narrative($summarizer, $ai)
            : null;

        $settings = TenantSettings::fromCurrentTenant();

        $contents = pdf()
            ->view('prf.wrapped.mission-wrapped-pdf', [
                'story' => $wrapped->wrappedData()?->supporterSafe(),
                'narrative' => $narrative,
                'organisation' => $settings->organizationName,
                'logo' => $settings->embeddableLogo(),
            ])
            ->generatePdfContent();

        $path = $wrapped->storagePath();

        throw_unless(
            MissionWrapped::disk()->put($path, $contents),
            RuntimeException::class,
            'The Wrapped PDF could not be stored.',
        );

        $wrapped->update([
            'status' => PRFProcessingStatus::COMPLETED,
            'narrative' => $narrative,
            'file_path' => $path,
            'completed_at' => now(),
        ]);
    }

    /**
     * The AI paragraph about the member's year. It is a nice-to-have: the Wrapped completes without
     * it when anything goes wrong, and nothing retries it.
     */
    private function narrative(ReportSummarizer $summarizer, AIServiceInterface $ai): ?string
    {
        $attributes = [
            'summarizable_type' => PRFMorphType::MISSION_WRAPPED->value,
            'summarizable_id' => $this->wrapped->id,
            'kind' => PRFReportSummaryKind::MISSION_WRAPPED->value,
        ];

        // A retry of this job must not pay for the same narrative twice.
        $written = ReportSummary::query()
            ->where($attributes)
            ->where('status', PRFProcessingStatus::COMPLETED)
            ->latest('id')
            ->first();

        if ($written !== null) {
            return $this->paragraph($written);
        }

        // Always a row of its own: an unfinished one belongs to whoever queued it.
        $summary = null;

        try {
            $summary = ReportSummary::create([
                ...$attributes,
                'status' => PRFProcessingStatus::PENDING,
                'requested_by' => $this->wrapped->requested_by,
            ]);

            return $this->paragraph($summarizer->summarize($summary, $ai));
        } catch (Throwable $exception) {
            // A paused summary is left pending by the summarizer; here it will never be picked up.
            $summary?->update(['status' => PRFProcessingStatus::FAILED]);

            Log::warning('Wrapped narrative skipped', [
                'wrapped' => $this->wrapped->ulid,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The section bodies only: the summary's `content` carries headings the narrative must not have.
     */
    private function paragraph(ReportSummary $summary): ?string
    {
        /** @var list<array{title: string, body: string}> $sections */
        $sections = $summary->sections ?? [];

        $paragraph = implode("\n\n", array_column($sections, 'body'));

        return $paragraph === '' ? null : $paragraph;
    }

    public function failed(Throwable $exception): void
    {
        if ($this->wrapped->refresh()->status !== PRFProcessingStatus::COMPLETED) {
            $this->wrapped->update(['status' => PRFProcessingStatus::FAILED, 'error' => $exception->getMessage()]);
        }

        Log::error('Mission Wrapped failed', ['wrapped' => $this->wrapped->ulid, 'error' => $exception->getMessage()]);
    }
}

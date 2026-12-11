<?php

namespace App\Jobs\ReportSummary;

use App\Contracts\Services\AIServiceInterface;
use App\Enums\PRFProcessingStatus;
use App\Exceptions\AIUnavailableException;
use App\Exceptions\IntegrationNotConfiguredException;
use App\Jobs\Middleware\SkipWhenIntegrationMissing;
use App\Models\ReportSummary;
use App\Services\AI\ReportSummarizer;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Throwable;

// Releases while AI is paused count as attempts; only thrown errors and timeouts are capped at 3.
#[Queue('long')]
#[Tries(30)]
#[MaxExceptions(3)]
#[Backoff([30, 120, 300])]
#[Timeout(540)]
class GenerateJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public function __construct(
        public ReportSummary $summary,
    ) {}

    public function uniqueId(): string
    {
        return "{$this->summary->summarizable_type->value}:{$this->summary->summarizable_id}:{$this->summary->kind->value}";
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new SkipWhenIntegrationMissing()];
    }

    public function handle(ReportSummarizer $summarizer, AIServiceInterface $ai): void
    {
        try {
            $summarizer->summarize($this->summary, $ai);
        } catch (AIUnavailableException|IntegrationNotConfiguredException $exception) {
            // Paused rows are already pending; an unconfigured job is dropped, so its row stays failed.
            throw $exception;
        } catch (Throwable $exception) {
            // A retry will pick this row up: keep it the one in progress, so a new request returns it.
            $this->summary->update(['status' => PRFProcessingStatus::PENDING]);

            throw $exception;
        }
    }

    public function failed(Throwable $exception): void
    {
        // A summary left pending would be returned for every new request and never written.
        if ($this->summary->refresh()->status !== PRFProcessingStatus::COMPLETED) {
            $this->summary->update(['status' => PRFProcessingStatus::FAILED, 'error' => $exception->getMessage()]);
        }

        Log::error('Report summary failed', ['summary' => $this->summary->ulid, 'error' => $exception->getMessage()]);
    }
}

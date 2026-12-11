<?php

namespace App\Services\AI;

use App\Contracts\HasAISummaryContext;
use App\Contracts\Services\AIServiceInterface;
use App\Enums\PRFProcessingStatus;
use App\Events\ReportSummary\ReportSummaryCompleted;
use App\Exceptions\AIUnavailableException;
use App\Models\ReportSummary;
use RuntimeException;
use Throwable;

/**
 * Writes the AI summary a ReportSummary record asks for.
 */
class ReportSummarizer
{
    public function summarize(ReportSummary $summary, AIServiceInterface $ai): ReportSummary
    {
        $summary->update(['status' => PRFProcessingStatus::PROCESSING, 'error' => null]);

        try {
            $subject = $summary->summarizable;

            if (!$subject instanceof HasAISummaryContext) {
                throw new RuntimeException('There is nothing to summarize: the record is gone or unsupported.');
            }

            $prompt = $subject->summaryPrompt($summary->kind, $subject->summaryContext($summary->kind));
            $sections = $this->sections($ai->structured($prompt));

            $summary->update([
                'status' => PRFProcessingStatus::COMPLETED,
                'content' => implode("\n\n", array_map(
                    fn(array $section): string => "## {$section['title']}\n\n{$section['body']}",
                    $sections,
                )),
                'sections' => $sections,
                'model' => $ai->modelFor($prompt->feature),
                'prompt_version' => $prompt->version,
            ]);
        } catch (AIUnavailableException $exception) {
            $summary->update([
                'status' => PRFProcessingStatus::PENDING,
                'error' => "AI is paused until {$exception->pausedUntil()->toDateString()}: monthly budget reached.",
            ]);

            throw $exception;
        } catch (Throwable $exception) {
            $summary->update(['status' => PRFProcessingStatus::FAILED, 'error' => $exception->getMessage()]);

            throw $exception;
        }

        ReportSummaryCompleted::dispatch($summary);

        return $summary;
    }

    /**
     * The model's output is not strictly bound to the schema, so only complete sections count.
     *
     * @param  array<array-key, mixed>  $response
     * @return list<array{title: string, body: string}>
     */
    private function sections(array $response): array
    {
        $sections = [];

        foreach (is_array($response['sections'] ?? null) ? $response['sections'] : [] as $section) {
            $title = is_array($section) ? $section['title'] ?? null : null;
            $body = is_array($section) ? $section['body'] ?? null : null;

            if (is_string($title) && is_string($body) && filled($title) && filled($body)) {
                $sections[] = ['title' => $title, 'body' => $body];
            }
        }

        if ($sections === []) {
            throw new RuntimeException('The AI response had no usable sections.');
        }

        return $sections;
    }
}

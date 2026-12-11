<?php

namespace App\Jobs\ReportSummary;

use App\Enums\PRFMorphType;
use App\Enums\PRFProcessingStatus;
use App\Models\ReportSummary;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Asks for a summary; it is written on the queue. While one is still in progress for the same
 * record and kind, that one is returned.
 */
class CreateJob
{
    use Dispatchable;

    /**
     * @param  array{summarizable_type: int, summarizable_ulid: string, kind: int, requested_by?: int|string|null}  $data
     */
    public function __construct(
        public array $data,
    ) {}

    public function handle(): ReportSummary
    {
        $modelClass = PRFMorphType::fromValue($this->data['summarizable_type'])->getModel();

        if (!is_subclass_of($modelClass, Model::class)) {
            throw new InvalidArgumentException("[{$modelClass}] cannot be summarized.");
        }

        $subject = $modelClass::query()->where('ulid', $this->data['summarizable_ulid'])->firstOrFail();

        $id = $subject->getKey();
        assert(is_int($id));

        $attributes = [
            'summarizable_type' => $this->data['summarizable_type'],
            'summarizable_id' => $id,
            'kind' => $this->data['kind'],
        ];

        // Two requests at once would otherwise each create a row, and only one would be queued.
        $lock = "report-summary:{$subject->getMorphClass()}:{$id}:{$this->data['kind']}";

        /** @var ReportSummary $summary */
        $summary = Cache::lock($lock, 10)->block(
            5,
            fn(): ReportSummary => (
                ReportSummary::query()
                    ->where($attributes)
                    ->whereIn('status', [PRFProcessingStatus::PENDING, PRFProcessingStatus::PROCESSING])
                    ->latest('id')
                    ->first() ?? ReportSummary::create([
                    ...$attributes,
                    'status' => PRFProcessingStatus::PENDING,
                    'requested_by' => $this->data['requested_by'] ?? null,
                ])
            ),
        );

        // The job is unique per record and kind, so this only queues one if none is waiting.
        GenerateJob::dispatch($summary);

        return $summary;
    }
}

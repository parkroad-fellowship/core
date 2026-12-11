<?php

namespace App\Jobs\MissionWrapped;

use App\Enums\PRFProcessingStatus;
use App\Models\Member;
use App\Models\MissionWrapped;
use Illuminate\Foundation\Bus\Dispatchable;
use Throwable;

/**
 * Asks for a new version of a member's Wrapped, unless one for that year is still being generated.
 * Completed and failed versions are left as they are, as are unfinished ones untouched for 24 hours,
 * which no longer count as being generated.
 */
class CreateJob
{
    use Dispatchable;

    /**
     * @param  array{member_ulid: string, year: int, requested_by?: int|null, with_narrative?: bool}  $data
     */
    public function __construct(
        public array $data,
    ) {}

    public function handle(): MissionWrapped
    {
        $member = Member::query()->where('ulid', $this->data['member_ulid'])->firstOrFail();

        $inFlight = MissionWrapped::query()
            ->where('member_id', $member->id)
            ->where('year', $this->data['year'])
            ->whereIn('status', [PRFProcessingStatus::PENDING, PRFProcessingStatus::PROCESSING])
            ->where('updated_at', '>=', now()->subDay())
            ->latest('id')
            ->first();

        if ($inFlight !== null) {
            return $inFlight;
        }

        $wrapped = MissionWrapped::create([
            'member_id' => $member->id,
            'year' => $this->data['year'],
            'status' => PRFProcessingStatus::PENDING,
            'with_narrative' => $this->data['with_narrative'] ?? true,
            'requested_by' => $this->data['requested_by'] ?? null,
        ]);

        try {
            $pending = GenerateJob::dispatch($wrapped);

            // The job is pushed when the PendingDispatch is destroyed, which must happen inside the try.
            unset($pending);
        } catch (Throwable $exception) {
            // On the sync queue the job has already run, and may have completed before something later threw.
            if ($wrapped->refresh()->status !== PRFProcessingStatus::COMPLETED) {
                $wrapped->update(['status' => PRFProcessingStatus::FAILED, 'error' => $exception->getMessage()]);
            }

            throw $exception;
        }

        return $wrapped;
    }
}

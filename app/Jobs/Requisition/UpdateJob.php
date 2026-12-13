<?php

namespace App\Jobs\Requisition;

use App\Enums\PRFApprovalStatus;
use App\Exceptions\InvalidStateTransition;
use App\Exceptions\StaleEdit;
use App\Jobs\Concerns\RefusesStaleEdits;
use App\Jobs\Concerns\ResolvesULIDs;
use App\Models\AccountingEvent;
use App\Models\Requisition;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class UpdateJob
{
    use Dispatchable;
    use RefusesStaleEdits;
    use ResolvesULIDs;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $data,
        public string $ulid,
    ) {}

    /**
     * The row stays locked from the checks to the write, so nothing lands in between.
     *
     * @throws InvalidStateTransition
     * @throws StaleEdit
     */
    public function handle(): Requisition
    {
        $attributes = $this->resolveULIDs(Arr::except($this->data, ['base', 'own']), [
            'accounting_event_ulid' => AccountingEvent::class,
        ]);

        return DB::transaction(function () use ($attributes): Requisition {
            $requisition = Requisition::query()->where('ulid', $this->ulid)->lockForUpdate()->firstOrFail();

            // Once sent, what the approver reads and where its credit is booked must not move. A recall
            // hands it back to the requester, with its credit reversed.
            throw_if(
                !in_array(
                    $requisition->approval_status,
                    [PRFApprovalStatus::PENDING, PRFApprovalStatus::RECALLED],
                    true,
                ),
                InvalidStateTransition::class,
                'This requisition has been sent for approval, so it can no longer be edited.',
            );

            $this->refuseStaleEdit($this->comparable($this->data), [
                'accounting_event_ulid' => $requisition->accountingEvent?->ulid,
                'requisition_date' => $requisition->requisition_date?->toDateString(),
                'responsible_desk' => $requisition->responsible_desk?->value,
                'remarks' => $requisition->remarks,
            ]);

            $requisition->update($attributes);

            return $requisition;
        });
    }

    /**
     * The dates reduced to the day, in the application's timezone, as they are stored.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function comparable(array $data): array
    {
        $day = fn(mixed $date): ?string => blank($date)
            ? null
            : Carbon::parse($date)->setTimezone(config('app.timezone'))->toDateString();

        if (array_key_exists('requisition_date', $data)) {
            $data['requisition_date'] = $day($data['requisition_date']);
        }

        if (array_key_exists('requisition_date', $data['base'] ?? [])) {
            $data['base']['requisition_date'] = $day($data['base']['requisition_date']);
        }

        if (array_key_exists('requisition_date', $data['own'] ?? [])) {
            $data['own']['requisition_date'] = array_map($day, $data['own']['requisition_date']);
        }

        return $data;
    }
}

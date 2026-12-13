<?php

namespace App\Jobs\PaymentInstruction;

use App\Models\PaymentInstruction;
use App\Models\Requisition;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CreateJob
{
    use Dispatchable;

    public function __construct(
        public array $data,
    ) {}

    public function handle(): PaymentInstruction
    {
        $data = $this->data;

        $requisition = Requisition::where('ulid', $data['requisition_ulid'])->firstOrFail();
        $data['requisition_id'] = $requisition->id;
        Arr::forget($data, 'requisition_ulid');

        return DB::transaction(function () use ($data): PaymentInstruction {
            Requisition::lockForChange($data['requisition_id']);

            return PaymentInstruction::create($data);
        });
    }
}

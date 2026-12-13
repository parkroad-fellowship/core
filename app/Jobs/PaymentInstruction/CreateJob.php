<?php

namespace App\Jobs\PaymentInstruction;

use App\Models\PaymentInstruction;
use App\Models\Requisition;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Arr;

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

        // The model sets the amount from the requisition total once the record exists.
        return PaymentInstruction::create($data)->refresh();
    }
}

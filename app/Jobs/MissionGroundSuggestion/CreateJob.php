<?php

namespace App\Jobs\MissionGroundSuggestion;

use App\Models\Member;
use App\Models\MissionGroundSuggestion;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Arr;

class CreateJob
{
    use Dispatchable;

    public function __construct(
        public array $data,
    ) {}

    public function handle(): MissionGroundSuggestion
    {
        $data = $this->data;

        $member = Member::query()->where('ulid', $data['suggestor_ulid'])->firstOrFail();

        return MissionGroundSuggestion::create([
            'ulid' => Arr::get($data, 'ulid'),
            'suggestor_id' => $member->id,
            'name' => $data['name'],
            'contact_person' => $data['contact_person'],
            'contact_number' => $data['contact_number'],
            'notes' => Arr::get($data, 'notes'),
        ]);
    }
}

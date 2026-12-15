<?php

namespace App\Jobs\DebriefNote;

use App\Events\DebriefNote\DebriefNoteSaved;
use App\Models\DebriefNote;
use App\Models\Mission;
use Illuminate\Foundation\Bus\Dispatchable;

class CreateJob
{
    use Dispatchable;

    public function __construct(
        public array $data,
    ) {}

    public function handle(): DebriefNote
    {
        $data = $this->data;

        $mission = Mission::query()->where('ulid', $data['mission_ulid'])->first();

        $debriefNote = DebriefNote::create([
            'ulid' => $data['ulid'] ?? null,
            'mission_id' => $mission->id,
            'note' => $data['note'],
        ]);

        DebriefNoteSaved::dispatch($debriefNote);

        return $debriefNote;
    }
}

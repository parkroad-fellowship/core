<?php

namespace App\Jobs\EventSubscription;

use App\Models\EventSubscription;
use App\Models\Member;
use App\Models\PRFEvent;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Arr;

class CreateJob
{
    use Dispatchable;

    public function __construct(
        public array $data,
    ) {}

    public function handle(): EventSubscription
    {
        $data = $this->data;

        $prfEvent = PRFEvent::query()->where('ulid', $data['event_ulid'])->first();

        $member = Member::query()->where('ulid', $data['member_ulid'])->first();

        // If an event subscription is soft deleted, restore it
        $eventSubscription = EventSubscription::query()
            ->where([
                'prf_event_id' => $prfEvent->id,
                'member_id' => $member->id,
            ])
            ->withTrashed()
            ->first();

        if ($eventSubscription) {
            $eventSubscription->restore();
            // The app goes on to use the ulid it sent, so the restored row takes it.
            $eventSubscription->update(['ulid' => Arr::get($data, 'ulid', $eventSubscription->ulid)]);
            $eventSubscription->refresh();

            return $eventSubscription;
        }

        // Otherwise, make a new entry
        return EventSubscription::create([
            'ulid' => Arr::get($data, 'ulid'),
            'prf_event_id' => $prfEvent->id,
            'member_id' => $member->id,
            'number_of_attendees' => $data['number_of_attendees'],
        ]);
    }
}

<?php

namespace App\Services\AI\Context;

use App\Enums\PRFTranscriptionStatus;
use App\Models\EventSpeaker;
use App\Models\PRFEvent;
use App\Models\PRFEventHandler;
use App\Models\PRFEventParticipant;
use App\Models\Transcript;
use Carbon\CarbonInterface;

/**
 * Everything the event report is written from. Registrants are only counted; the organising
 * team and speakers are named.
 */
class EventSummaryContext
{
    /**
     * @return array<string, mixed>
     */
    public static function for(PRFEvent $event): array
    {
        $event->load(['eventSpeakers.speaker', 'eventHandlers.member', 'participants.member', 'media']);

        return [
            'event' => [
                'name' => $event->name,
                'description' => $event->description,
                'venue' => $event->venue,
                'starts' => self::moment($event, 'start'),
                'ends' => self::moment($event, 'end'),
                'capacity' => $event->capacity,
            ],
            'attendance' => [
                'registrations' => $event->eventSubscriptions()->count(),
                'expected_attendees' => (int) $event->eventSubscriptions()->sum('number_of_attendees'),
                // Check-ins are not recorded.
                'attended' => null,
            ],
            'participants_by_role' => [
                'handlers' => $event
                    ->eventHandlers
                    ->map(fn(PRFEventHandler $handler) => $handler->member?->full_name)
                    ->filter()
                    ->values()
                    ->all(),
                'committee' => $event
                    ->participants
                    ->map(fn(PRFEventParticipant $participant) => $participant->member?->full_name)
                    ->filter()
                    ->values()
                    ->all(),
            ],
            'speakers' => $event
                ->eventSpeakers
                ->map(fn(EventSpeaker $speaker): array => [
                    'name' => $speaker->speaker?->name,
                    'topic' => $speaker->topic,
                ])
                ->values()
                ->all(),
            // One per transcript: the collection also holds the originals the audio was converted from.
            'recordings' => $event
                ->transcripts()
                ->where('status', PRFTranscriptionStatus::SUCCEEDED)
                ->with(['media', 'latestCompletedSummary'])
                ->orderBy('id')
                ->get()
                ->map(fn(Transcript $transcript): array => [
                    'title' => (string) $transcript->media?->name,
                    'summary' => $transcript->latestCompletedSummary?->content,
                ])
                ->all(),
        ];
    }

    private static function moment(PRFEvent $event, string $edge): string
    {
        $date = $event->getAttribute("{$edge}_date");
        $time = $event->getAttribute("{$edge}_time");

        return trim(
            ($date instanceof CarbonInterface ? $date->toDateString() : '') . ' ' . (is_string($time) ? $time : ''),
        );
    }
}

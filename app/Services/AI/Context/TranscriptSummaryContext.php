<?php

namespace App\Services\AI\Context;

use App\Models\Mission;
use App\Models\MissionQuestion;
use App\Models\MissionSession;
use App\Models\PRFEvent;
use App\Models\Transcript;
use Carbon\CarbonInterface;

/**
 * What a recording summary is written from.
 */
class TranscriptSummaryContext
{
    private const MAX_CHARACTERS = 200_000;

    /**
     * @return array{recording: array{of: string, title: string, locale: ?string, duration_seconds: ?int, speaker_count: ?int}, transcript: string, truncated: bool}
     */
    public static function for(Transcript $transcript): array
    {
        $text = (string) $transcript->transcription_content;

        return [
            'recording' => [
                'of' => $transcript->transcriptable_type?->getName() ?? 'Recording',
                'title' => self::title($transcript),
                'locale' => $transcript->locale,
                'duration_seconds' => $transcript->duration_seconds,
                'speaker_count' => $transcript->speaker_count,
            ],
            'transcript' => mb_substr($text, 0, self::MAX_CHARACTERS),
            'truncated' => mb_strlen($text) > self::MAX_CHARACTERS,
        ];
    }

    private static function title(Transcript $transcript): string
    {
        $owner = $transcript->transcriptable;

        return match (true) {
            $owner instanceof PRFEvent => (string) $owner->name,
            $owner instanceof MissionQuestion => (string) $owner->question,
            $owner instanceof MissionSession => self::sessionTitle($owner),
            $owner instanceof Mission => (string) data_get($owner, 'school.name'),
            default => '',
        };
    }

    /**
     * Sessions have no title of their own: the school, class and date identify one.
     */
    private static function sessionTitle(MissionSession $session): string
    {
        $startsAt = $session->getAttribute('starts_at');

        return implode(' ', array_filter(
            [
                data_get($session, 'mission.school.name'),
                data_get($session, 'classGroup.name'),
                $startsAt instanceof CarbonInterface ? $startsAt->toDateString() : null,
            ],
            is_string(...),
        ));
    }
}

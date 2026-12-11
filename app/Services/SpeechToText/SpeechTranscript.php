<?php

namespace App\Services\SpeechToText;

/**
 * A cleaned-up transcription result.
 */
final readonly class SpeechTranscript
{
    /**
     * @param  list<array{speaker: ?int, offset: float, duration: float, locale: ?string, text: string}>  $phrases  Offsets and durations are in seconds.
     */
    public function __construct(
        public string $text,
        public array $phrases,
        public ?string $locale,
        public int $durationSeconds,
        public int $speakerCount,
    ) {}

    public function isEmpty(): bool
    {
        return $this->phrases === [];
    }
}

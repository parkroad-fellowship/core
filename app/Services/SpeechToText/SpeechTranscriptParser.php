<?php

namespace App\Services\SpeechToText;

/**
 * Turns an Azure batch transcription result file into speaker-labelled text. Only the first
 * channel and the best alternative of each phrase are read.
 */
class SpeechTranscriptParser
{
    private const TICKS_PER_SECOND = 10_000_000;

    /** A pause this long starts a new paragraph, once there is enough text for one. */
    private const PAUSE_SECONDS = 2.0;

    private const MINIMUM_PARAGRAPH = 200;

    /** Someone who never pauses still gets paragraphs. */
    private const MAXIMUM_PARAGRAPH = 700;

    /**
     * @param  array<array-key, mixed>  $result
     */
    public function parse(array $result): SpeechTranscript
    {
        $phrases = $this->phrases($result);
        $locales = array_count_values(array_filter(array_column($phrases, 'locale')));
        arsort($locales);

        return new SpeechTranscript(
            text: $this->format($phrases),
            phrases: $phrases,
            locale: array_key_first($locales),
            durationSeconds: (int) round($this->number($result['durationInTicks'] ?? null) / self::TICKS_PER_SECOND),
            speakerCount: count(array_unique(array_filter(
                array_column($phrases, 'speaker'),
                fn(?int $speaker): bool => $speaker !== null,
            ))),
        );
    }

    /**
     * A labelled paragraph for each turn, with long turns split further. A phrase with no speaker
     * continues the current turn.
     *
     * @param  list<array{speaker: ?int, offset: float, duration: float, locale: ?string, text: string}>  $phrases
     */
    public function format(array $phrases): string
    {
        $paragraphs = [];
        $paragraph = '';
        $current = null;
        $spokenUntil = 0.0;

        foreach ($phrases as $phrase) {
            $speaker = $phrase['speaker'];
            $newTurn = $speaker !== null && $speaker !== $current;
            $length = mb_strlen($paragraph);
            $full =
                $length >= self::MAXIMUM_PARAGRAPH
                || $length >= self::MINIMUM_PARAGRAPH && ($phrase['offset'] - $spokenUntil) >= self::PAUSE_SECONDS;
            $spokenUntil = $phrase['offset'] + $phrase['duration'];

            if ($paragraph !== '' && !$newTurn && !$full) {
                $paragraph .= " {$phrase['text']}";

                continue;
            }

            if ($paragraph !== '') {
                $paragraphs[] = $paragraph;
            }

            $paragraph = $newTurn ? "Speaker {$speaker}: {$phrase['text']}" : $phrase['text'];
            $current = $speaker ?? $current;
        }

        if ($paragraph !== '') {
            $paragraphs[] = $paragraph;
        }

        return implode("\n\n", $paragraphs);
    }

    /**
     * @param  array<array-key, mixed>  $result
     * @return list<array{speaker: ?int, offset: float, duration: float, locale: ?string, text: string}>
     */
    private function phrases(array $result): array
    {
        $phrases = [];

        foreach (is_array($result['recognizedPhrases'] ?? null) ? $result['recognizedPhrases'] : [] as $phrase) {
            if (!is_array($phrase) || ($phrase['channel'] ?? 0) !== 0) {
                continue;
            }

            $best = is_array($phrase['nBest'] ?? null) ? $phrase['nBest'][0] ?? null : null;
            $text = is_array($best) ? $best['display'] ?? null : null;

            if (!is_string($text) || blank($text)) {
                continue;
            }

            $speaker = $phrase['speaker'] ?? null;
            $locale = $phrase['locale'] ?? null;

            $phrases[] = [
                'speaker' => is_int($speaker) ? $speaker : null,
                'offset' => $this->number($phrase['offsetInTicks'] ?? null) / self::TICKS_PER_SECOND,
                'duration' => $this->number($phrase['durationInTicks'] ?? null) / self::TICKS_PER_SECOND,
                'locale' => is_string($locale) ? $locale : null,
                'text' => trim($text),
            ];
        }

        usort($phrases, fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);

        return $phrases;
    }

    private function number(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }
}

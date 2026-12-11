<?php

namespace App\Services\SpeechToText;

/**
 * Turns an Azure batch transcription result file into speaker-labelled text. Only the first
 * channel and the best alternative of each phrase are read.
 */
class SpeechTranscriptParser
{
    private const TICKS_PER_SECOND = 10_000_000;

    /**
     * @param  array<array-key, mixed>  $result
     */
    public function parse(array $result): SpeechTranscript
    {
        $phrases = $this->phrases($result);
        $locales = array_count_values(array_filter(array_column($phrases, 'locale')));
        arsort($locales);

        return new SpeechTranscript(
            text: $this->text($phrases),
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

    /**
     * One paragraph per turn. A phrase with no speaker continues the current turn.
     *
     * @param  list<array{speaker: ?int, offset: float, duration: float, locale: ?string, text: string}>  $phrases
     */
    private function text(array $phrases): string
    {
        $paragraphs = [];
        $current = null;

        foreach ($phrases as $phrase) {
            $speaker = $phrase['speaker'];

            if ($paragraphs !== [] && ($speaker === null || $speaker === $current)) {
                $paragraphs[array_key_last($paragraphs)] .= " {$phrase['text']}";

                continue;
            }

            $current = $speaker;
            $paragraphs[] = $speaker === null ? $phrase['text'] : "Speaker {$speaker}: {$phrase['text']}";
        }

        return implode("\n\n", $paragraphs);
    }

    private function number(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }
}

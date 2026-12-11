<?php

use App\Services\SpeechToText\SpeechTranscript;
use App\Services\SpeechToText\SpeechTranscriptParser;

function parsedSpeechFixture(): SpeechTranscript
{
    /** @var array<string, mixed> $result */
    $result = json_decode((string) file_get_contents(base_path('tests/Fixtures/speech/transcription.json')), true);

    return new SpeechTranscriptParser()->parse($result);
}

it('keeps only the best alternative of each phrase', function () {
    $text = parsedSpeechFixture()->text;

    expect(substr_count($text, 'Good morning students.'))
        ->toBe(1)
        ->and(substr_count($text, 'Asante sana.'))
        ->toBe(1)
        ->and($text)
        ->not->toContain('Alternative');
});

it('orders phrases by offset', function () {
    $offsets = array_column(parsedSpeechFixture()->phrases, 'offset');

    expect($offsets)->toBe([0.5, 3.0, 8.0, 11.0, 13.0]);
});

it('ignores channels other than the first', function () {
    expect(parsedSpeechFixture()->text)->not->toContain('Second channel noise.');
});

it('labels speakers and joins their consecutive phrases', function () {
    $transcript = parsedSpeechFixture();

    expect($transcript->text)
        ->toBe(
            "Speaker 1: Good morning students. Today we read John chapter three.\n\n"
            . "Speaker 2: Asante sana. Habari zenu.\n\n"
            . 'Speaker 1: Let us pray.',
        )
        ->and($transcript->speakerCount)
        ->toBe(2);
});

it('picks the most common locale', function () {
    $transcript = parsedSpeechFixture();

    expect($transcript->locale)->toBe('en-KE')->and($transcript->durationSeconds)->toBe(123);
});

it('leaves out speaker labels when Azure separated none', function () {
    $transcript = new SpeechTranscriptParser()->parse([
        'recognizedPhrases' => [
            ['offsetInTicks' => 0, 'nBest' => [['display' => 'One.']]],
            ['offsetInTicks' => 10, 'nBest' => [['display' => 'Two.']]],
        ],
    ]);

    expect($transcript->text)->toBe('One. Two.')->and($transcript->speakerCount)->toBe(0);
});

it('treats a result with no phrases as empty', function () {
    $transcript = new SpeechTranscriptParser()->parse(['recognizedPhrases' => []]);

    expect($transcript->isEmpty())->toBeTrue()->and($transcript->text)->toBe('');
});

/**
 * One speaker's phrases of $length characters each, $pause seconds apart, as Azure reports them.
 */
function speechFromOneSpeaker(int $count, int $length, float $pause): SpeechTranscript
{
    $phrases = [];

    for ($index = 0; $index < $count; $index++) {
        $phrases[] = [
            'speaker' => 1,
            'offsetInTicks' => (int) ($index * (5 + $pause) * 10_000_000),
            'durationInTicks' => 5 * 10_000_000,
            'nBest' => [['display' => str_repeat(chr(ord('a') + $index), $length - 1) . '.']],
        ];
    }

    return new SpeechTranscriptParser()->parse(['recognizedPhrases' => $phrases]);
}

it('starts a new paragraph at a pause in a long turn', function () {
    $paragraphs = explode("\n\n", speechFromOneSpeaker(count: 2, length: 250, pause: 3)->text);

    expect($paragraphs)
        ->toHaveCount(2)
        ->and($paragraphs[0])
        ->toStartWith('Speaker 1: a')
        // The same speaker carries on, so there is no second label.
        ->and($paragraphs[1])
        ->toStartWith('b');
});

it('keeps a short turn together across a pause', function () {
    expect(speechFromOneSpeaker(count: 3, length: 40, pause: 3)->text)->not->toContain("\n");
});

it('breaks up a long turn that has no pauses', function () {
    $paragraphs = explode("\n\n", speechFromOneSpeaker(count: 20, length: 100, pause: 0.2)->text);

    expect(count($paragraphs))
        ->toBeGreaterThan(1)
        ->and(max(array_map(strlen(...), $paragraphs)))
        ->toBeLessThanOrEqual(820);
});

<?php

namespace App\Contracts\Services;

use RuntimeException;

interface AudioConverterInterface
{
    /**
     * Convert $source to the 16 kHz mono WAV that speech recognition expects.
     *
     * @throws RuntimeException when the audio cannot be converted.
     */
    public function toSpeechWav(string $source, string $target): void;
}

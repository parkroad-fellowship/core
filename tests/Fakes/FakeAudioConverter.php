<?php

namespace Tests\Fakes;

use App\Contracts\Services\AudioConverterInterface;
use RuntimeException;

class FakeAudioConverter implements AudioConverterInterface
{
    public function __construct(
        private readonly bool $failing = false,
    ) {}

    public function toSpeechWav(string $source, string $target): void
    {
        if ($this->failing) {
            throw new RuntimeException('Conversion failed.');
        }

        copy($source, $target);
    }
}

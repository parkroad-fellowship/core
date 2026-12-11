<?php

namespace App\Services\SpeechToText;

use App\Contracts\Services\AudioConverterInterface;
use RuntimeException;
use Symfony\Component\Process\Process;

class FFmpegAudioConverter implements AudioConverterInterface
{
    public function toSpeechWav(string $source, string $target): void
    {
        $process = new Process(['ffmpeg', '-y', '-i', $source, '-ar', '16000', '-ac', '1', $target]);
        $process->setTimeout(300);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(
                'ffmpeg could not convert the audio: ' . substr($process->getErrorOutput(), -500),
            );
        }
    }
}

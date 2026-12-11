<?php

namespace App\Contracts\Services;

/**
 * Batch transcription. Every method throws AIUnavailableException while Speech is paused, and
 * SpeechRequestException when the request is refused for any other reason.
 */
interface SpeechToTextServiceInterface
{
    /**
     * Submit audio files for transcription.
     *
     * @param  string[]  $contentUrls
     * @return array{self: string, status: string}
     */
    public function transcribe(array $contentUrls, string $displayName): array;

    /**
     * Get the status of a transcription job.
     *
     * @return array{status: string, properties?: array<string, mixed>, links?: array{files?: string}}
     */
    public function getTranscriptionStatus(string $statusUrl): array;

    /**
     * Get the transcription files for a completed job.
     *
     * @return array{values: list<array{kind: string, links: array{contentUrl: string}}>}
     */
    public function getTranscriptionFiles(string $filesUrl): array;

    /**
     * Remove a transcription job and Azure's copy of its results.
     */
    public function deleteTranscription(string $statusUrl): void;
}

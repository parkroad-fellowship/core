<?php

namespace App\Services\SpeechToText;

use App\Contracts\Services\SpeechToTextServiceInterface;
use App\Exceptions\AIUnavailableException;
use App\Exceptions\SpeechRequestException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AzureSpeechService implements SpeechToTextServiceInterface
{
    public function transcribe(array $contentUrls, string $displayName): array
    {
        $candidateLocales = config()->array('prf.app.azure_speech.candidate_locales');
        $region = config()->string('prf.app.azure_speech.region');

        $response = $this->request()->post(
            "https://{$region}.api.cognitive.microsoft.com/speechtotext/v3.2/transcriptions",
            [
                'contentUrls' => $contentUrls,
                'locale' => 'en-KE',
                'displayName' => $displayName,
                'properties' => [
                    'wordLevelTimestampsEnabled' => false,
                    'diarizationEnabled' => true,
                    'diarization' => ['speakers' => ['minCount' => 1, 'maxCount' => 6]],
                    'languageIdentification' => ['candidateLocales' => $candidateLocales],
                    // Outlasts a cost-guard pause, which can run to the end of the month. Deleted sooner on success.
                    'timeToLive' => 'PT720H',
                ],
            ],
        );

        /** @var array{self: string, status: string} */
        return $this->checked($response)->json();
    }

    public function getTranscriptionStatus(string $statusUrl): array
    {
        /** @var array{status: string, properties?: array<string, mixed>, links?: array{files?: string}} */
        return $this->checked($this->request()->get($statusUrl))->json();
    }

    public function getTranscriptionFiles(string $filesUrl): array
    {
        /** @var array{values: list<array{kind: string, links: array{contentUrl: string}}>} */
        return $this->checked($this->request()->get($filesUrl))->json();
    }

    public function deleteTranscription(string $statusUrl): void
    {
        $this->checked($this->request()->delete($statusUrl));
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()
            ->asJson()
            ->withHeaders(['Ocp-Apim-Subscription-Key' => config('prf.app.azure_speech.subscription_key')]);
    }

    private function checked(Response $response): Response
    {
        if ($response->successful()) {
            return $response;
        }

        // The cost guard switches Speech off when the monthly budget is reached.
        if (
            $response->status() === 403
            && Str::contains($response->body(), 'public access is disabled', ignoreCase: true)
        ) {
            throw new AIUnavailableException();
        }

        $errorCode = $response->json('error.code') ?? $response->json('code');

        throw new SpeechRequestException($response->status(), is_string($errorCode) ? $errorCode : null);
    }
}

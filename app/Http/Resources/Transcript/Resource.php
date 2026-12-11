<?php

namespace App\Http\Resources\Transcript;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\Transcript
 */
class Resource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'entity' => 'transcript',

            'ulid' => $this->ulid,

            'transcriptable_type' => $this->transcriptable_type,
            'transcriptable' => $this->whenLoaded('transcriptable', function () {
                if ($this->transcriptable === null) {
                    return null;
                }

                return [
                    'entity' => str($this->transcriptable->getTable())->singular()->replace('_', '-')->value(),
                    'ulid' => $this->transcriptable->getAttribute('ulid'),
                ];
            }),

            'audio_url' => $this->shareURL('audio'),
            'transcript_url' => $this->shareURL('text'),
            // Older mobile clients read this one.
            'transcription_content_url' => $this->shareURL('text'),
            'status' => $this->status->value,
            'locale' => $this->locale,
            'duration_seconds' => $this->duration_seconds,
            'speaker_count' => $this->speaker_count,
            'error' => $this->error,
            'transcription_content' => $this->transcription_content,

            'latest_summary' => $this->when(
                $request->user()?->can(\App\Models\ReportSummary::permission('view')) ?? false,
                fn() => new \App\Http\Resources\ReportSummary\Resource($this->whenLoaded('latestReportSummary')),
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,

            'media' => new \App\Http\Resources\Media\Resource($this->whenLoaded('media')),
        ];
    }
}

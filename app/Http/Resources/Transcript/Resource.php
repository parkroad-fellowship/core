<?php

namespace App\Http\Resources\Transcript;

use App\Enums\PRFMorphType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\QueryBuilder\QueryBuilderRequest;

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
            // The transcript endpoints always load the owner for `mission_ulid`, so there it is only emitted on request.
            'transcriptable' => $this->when(
                !$request->routeIs('api.transcripts.*')
                || QueryBuilderRequest::fromRequest($request)->includes()->contains('transcriptable'),
                fn() => $this->whenLoaded('transcriptable', fn(): ?array => $this->transcriptableSummary()),
            ),

            'mission_ulid' => $this->missionULID(),
            'mission_session_ulid' => $this->mission_session_id === null ? null : $this->missionSession?->ulid,
            'recorded_at' => $this->recorded_at,
            // Only mission recordings carry a time, and only the session filler puts one on a
            // session without saying a person did.
            'linked_by_ai' =>
                $this->recorded_at !== null
                    && $this->mission_session_id !== null
                    && $this->linked_by_person_at === null,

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

    /**
     * @return array{entity: string, ulid: mixed}|null
     */
    private function transcriptableSummary(): ?array
    {
        if ($this->transcriptable === null) {
            return null;
        }

        return [
            'entity' => str($this->transcriptable->getTable())->singular()->replace('_', '-')->value(),
            'ulid' => $this->transcriptable->getAttribute('ulid'),
        ];
    }

    private function missionULID(): ?string
    {
        if ($this->transcriptable_type === PRFMorphType::MISSION) {
            return $this->transcriptable?->getAttribute('ulid');
        }

        return $this->mission_session_id === null ? null : $this->missionSession?->mission?->ulid;
    }
}

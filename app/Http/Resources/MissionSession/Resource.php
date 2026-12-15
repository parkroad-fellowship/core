<?php

namespace App\Http\Resources\MissionSession;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'entity' => 'mission-session',

            'ulid' => $this->ulid,

            'starts_at' => $this->starts_at,
            'ends_at' => $this->ends_at,
            'notes' => $this->notes,
            'order' => $this->order,
            'source' => $this->source,
            'edited_by_person_at' => $this->edited_by_person_at,

            'facilitator' => new \App\Http\Resources\Member\Resource($this->whenLoaded('facilitator')),
            'speaker' => new \App\Http\Resources\Member\Resource($this->whenLoaded('speaker')),
            'external_speaker' => $this->whenLoaded('externalSpeaker', fn(): array => [
                'ulid' => $this->externalSpeaker->ulid,
                'name' => $this->externalSpeaker->name,
            ]),
            'class_group' => new \App\Http\Resources\ClassGroup\Resource($this->whenLoaded('classGroup')),
            'mission' => new \App\Http\Resources\Mission\Resource($this->whenLoaded('mission')),
            'media' => \App\Http\Resources\Media\Resource::collection($this->whenLoaded('media')),
            'transcripts' => \App\Http\Resources\Transcript\Resource::collection($this->whenLoaded('transcripts')),
        ];
    }
}

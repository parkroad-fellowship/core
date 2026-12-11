<?php

namespace App\Http\Resources\MissionWrapped;

use App\Models\MissionWrapped;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A stored Wrapped or an unsaved preview, which has no ULID, status, links or timestamps.
 */
class Resource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var MissionWrapped $wrapped */
        $wrapped = $this->resource;

        return [
            'entity' => 'mission-wrapped',

            'ulid' => $wrapped->ulid,

            'year' => $wrapped->year,
            'status' => $wrapped->status?->value,
            'member' => new \App\Http\Resources\Member\Resource($this->whenLoaded('member')),

            'member_name' => $wrapped->data['member_name'] ?? null,
            'field' => $wrapped->data['field'] ?? null,
            'reach' => $wrapped->data['reach'] ?? null,
            'impact' => $wrapped->data['impact'] ?? null,
            'team' => $wrapped->data['team'] ?? null,
            'beyond' => $wrapped->data['beyond'] ?? null,
            'growth' => $wrapped->data['growth'] ?? null,

            'narrative' => $wrapped->narrative,
            'share_url' => $this->when($wrapped->isReady(), fn() => $wrapped->shareURL()),
            'pdf_url' => $this->when($wrapped->isReady(), fn() => $wrapped->pdfURL()),

            'computed_at' => $wrapped->data['computed_at'] ?? null,
            'completed_at' => $wrapped->completed_at,
            'created_at' => $wrapped->created_at,
            'updated_at' => $wrapped->updated_at,
        ];
    }
}

<?php

namespace App\Http\Resources\SoulTally;

use App\Models\SoulTally;
use App\Services\Souls\SoulSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SoulTally
 */
class Resource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'entity' => 'soul-tally',

            'ulid' => $this->ulid,
            'decision_type' => $this->decision_type->value,
            'count' => $this->count,
            'named_count' => $this->named_souls_count,
            'total' => SoulSummary::combine($this->count, $this->named_souls_count),
            'notes' => $this->notes,

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,

            'mission' => new \App\Http\Resources\Mission\Resource($this->whenLoaded('mission')),
        ];
    }
}

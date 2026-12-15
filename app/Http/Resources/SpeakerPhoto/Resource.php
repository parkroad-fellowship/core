<?php

namespace App\Http\Resources\SpeakerPhoto;

use App\Helpers\Utils;
use App\Models\Speaker;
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
        // Conversions are queued: serve the original until the thumbnail exists.
        $thumb = $this->resource->hasGeneratedConversion(Speaker::THUMB_CONVERSION) ? Speaker::THUMB_CONVERSION : '';

        return [
            'entity' => 'speaker-photo',
            'id' => $this->uuid,
            'thumb_url' => $this->url($thumb),
            'original_url' => $this->url(''),
        ];
    }

    private function url(string $conversion): string
    {
        return match ($this->resource->disk) {
            'azure' => Utils::convertAzureURLToMediaURL($this->resource->getTemporaryUrl(
                now()->addDays(3),
                $conversion,
            )),
            default => $this->resource->getUrl($conversion),
        };
    }
}

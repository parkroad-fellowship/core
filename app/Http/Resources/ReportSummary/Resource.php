<?php

namespace App\Http\Resources\ReportSummary;

use App\Models\ReportSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ReportSummary
 */
class Resource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'entity' => 'report-summary',

            'ulid' => $this->ulid,

            'kind' => $this->kind->value,
            'status' => $this->status->value,
            'content' => $this->content,
            'sections' => $this->sections,
            'model' => $this->model,

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}

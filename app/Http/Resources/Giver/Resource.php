<?php

namespace App\Http\Resources\Giver;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Someone money has come from before, as their latest receipted line has them.
 */
class Resource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'entity' => 'giver',

            'name' => $this->counterparty,
            'phone' => $this->giver_phone,

            'member' => new \App\Http\Resources\Member\Resource($this->whenLoaded('member')),
        ];
    }
}

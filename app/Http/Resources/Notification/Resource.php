<?php

namespace App\Http\Resources\Notification;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class Resource extends JsonResource
{
    /**
     * A notification has no ULID: its id is the UUID Laravel gives it.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'entity' => 'notification',

            'id' => $this->id,

            'type' => $this->data['type'],
            'title' => $this->data['title'] ?? null,
            'body' => $this->data['body'] ?? null,
            'target' => [
                'kind' => $this->data['target']['kind'] ?? null,
                // Always an object, also when there are none.
                'ulids' => (object) ($this->data['target']['ulids'] ?? []),
            ],
            'read_at' => $this->read_at,
            'created_at' => $this->created_at,
        ];
    }
}

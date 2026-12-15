<?php

namespace App\Http\Resources\MissionSubscription;

use App\Models\Course;
use App\Models\MissionSubscription;
use App\Services\Missions\CourseworkCheck;
use App\Services\Missions\CourseworkLookup;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\AbstractPaginator;

class Resource extends JsonResource
{
    /**
     * A list reads its coursework and exemptors once, before any row is rendered.
     */
    public static function collection($resource)
    {
        if (is_iterable($resource)) {
            self::prime($resource instanceof AbstractPaginator ? $resource->getCollection() : $resource);
        }

        return parent::collection($resource);
    }

    /**
     * @param  iterable<MissionSubscription>  $subscriptions
     */
    public static function prime(iterable $subscriptions): void
    {
        $rows = new Collection(collect($subscriptions)->all());

        // A row's loaded mission renders the signed-in member's own subscription, so that one is read too.
        foreach ($rows->all() as $row) {
            if (
                !$row->relationLoaded('mission') || !$row->mission?->relationLoaded('loggedInMemberMissionSubscription')
            ) {
                continue;
            }

            if ($row->mission->loggedInMemberMissionSubscription !== null) {
                $rows->push($row->mission->loggedInMemberMissionSubscription);
            }
        }

        self::lookup(request())->prime($rows);
        $rows->loadMissing('exemptedBy');
    }

    /**
     * Kept on the request, so nothing read here outlives it.
     */
    private static function lookup(Request $request): CourseworkLookup
    {
        if (!$request->attributes->has(CourseworkLookup::class)) {
            $request->attributes->set(CourseworkLookup::class, new CourseworkLookup());
        }

        return $request->attributes->get(CourseworkLookup::class);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $coursework = app(CourseworkCheck::class);
        $missing = self::lookup($request)->missing($this->resource);

        return [
            'entity' => 'mission-subscription',

            'ulid' => $this->ulid,
            'status' => $this->status,
            'mission_role' => $this->mission_role,

            'missing_courses' => $missing->map(fn(Course $course) => [
                'ulid' => $course->ulid,
                'name' => $course->name,
            ])->values(),
            'is_exempt' => $this->exempted_at !== null,
            'exemption' => $this->exempted_at === null
                ? null
                : [
                    'by' => $this->exemptedBy?->name,
                    'at' => $this->exempted_at,
                    'reason' => $this->exemption_reason,
                ],
            'is_held' => $coursework->isHeld($this->resource, $missing),

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,

            'mission' => new \App\Http\Resources\Mission\Resource($this->whenLoaded('mission')),
            'member' => new \App\Http\Resources\Member\Resource($this->whenLoaded('member')),
        ];
    }
}

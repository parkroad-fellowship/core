<?php

namespace App\Http\Resources\Mission;

use App\Services\Souls\SoulSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\AbstractPaginator;

class Resource extends JsonResource
{
    /**
     * The subscriptions of every listed mission are primed together, not mission by mission.
     */
    public static function collection($resource)
    {
        if (is_iterable($resource)) {
            $missions = $resource instanceof AbstractPaginator ? $resource->getCollection() : collect($resource);

            \App\Http\Resources\MissionSubscription\Resource::prime($missions->flatMap(function (
                mixed $mission,
            ): array {
                if (!$mission instanceof \App\Models\Mission) {
                    return [];
                }

                $own = $mission->relationLoaded('loggedInMemberMissionSubscription')
                    ? $mission->loggedInMemberMissionSubscription
                    : null;

                return [
                    ...($mission->relationLoaded('missionSubscriptions') ? $mission->missionSubscriptions : []),
                    ...($own === null ? [] : [$own]),
                ];
            }));
        }

        return parent::collection($resource);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $mission = $this->resource;

        return [
            'entity' => 'mission',

            'ulid' => $this->ulid,

            'start_date' => $this->start_date,
            'start_time' => $this->start_time,
            'end_date' => $this->end_date,
            'end_time' => $this->end_time,
            'capacity' => $this->capacity,
            'mission_prep_notes' => $this->mission_prep_notes,
            'whats_app_link' => $this->whats_app_link,
            'status' => $this->resource instanceof \App\Models\Mission ? $this->resource->status->enum()->value : null,
            'status_reason' => $this->resource instanceof \App\Models\Mission ? $this->resource->status_reason : null,
            'theme' => $this->theme,
            'mission_subscriptions_needed' => $this->mission_subscriptions_needed,
            'dressing_recommendations' => $this->dressing_recommendations,
            'activity_recommendations' => $this->activity_recommendations,

            'summary' => $this->when(
                $request->user()?->can(\App\Models\ReportSummary::permission('view')) ?? false,
                fn() => new \App\Http\Resources\ReportSummary\Resource($this->whenLoaded('latestReportSummary')),
            ),

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,

            'school_term' => new \App\Http\Resources\SchoolTerm\Resource($this->whenLoaded('schoolTerm')),
            'mission_type' => new \App\Http\Resources\MissionType\Resource($this->whenLoaded('missionType')),
            'school' => new \App\Http\Resources\School\Resource($this->whenLoaded('school')),
            'mission_subscriptions' => \App\Http\Resources\MissionSubscription\Resource::collection($this->whenLoaded(
                'missionSubscriptions',
            )),
            'logged_in_member_mission_subscription' =>
                new \App\Http\Resources\MissionSubscription\Resource($this->whenLoaded(
                    'loggedInMemberMissionSubscription',
                )),
            'weather_forecasts' => \App\Http\Resources\WeatherForecast\Resource::collection($this->whenLoaded(
                'weatherForecasts',
            )),
            'courses' => \App\Http\Resources\Course\Resource::collection($this->whenLoaded('courses')),
            'unlinked_recordings' => $this->when(
                $request->user()?->can(\App\Models\Transcript::permission('view')) ?? false,
                // Each recording is chaperoned to this mission; unset so it isn't printed back inside itself.
                function () {
                    return $this->whenLoaded('unlinkedRecordings', function () {
                        /** @var \App\Models\Mission $mission */
                        $mission = $this->resource;
                        $mission->unlinkedRecordings->each(
                            fn(\App\Models\Transcript $recording) => $recording->unsetRelation('transcriptable'),
                        );

                        return \App\Http\Resources\Transcript\Resource::collection($mission->unlinkedRecordings);
                    });
                },
            ),
            'media' => \App\Http\Resources\Media\Resource::collection($this->whenLoaded('media')),
            'accounting_event' => new \App\Http\Resources\AccountingEvent\Resource($this->whenLoaded(
                'accountingEvent',
            )),
            'offline_members' => \App\Http\Resources\MissionOfflineMember\Resource::collection($this->whenLoaded(
                'offlineMembers',
            )),
            'soul_tallies' => \App\Http\Resources\SoulTally\Resource::collection($this->whenLoaded('soulTallies')),
            'souls_summary' => $this->when(
                $mission instanceof \App\Models\Mission
                && $mission->relationLoaded('souls')
                && $mission->relationLoaded('soulTallies'),
                function () use ($mission): ?array {
                    return $mission instanceof \App\Models\Mission
                        ? SoulSummary::fromLoaded($mission->souls, $mission->soulTallies)->toArray()
                        : null;
                },
            ),
        ];
    }
}

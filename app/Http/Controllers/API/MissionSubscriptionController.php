<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\MissionSubscription\CreateRequest;
use App\Http\Requests\MissionSubscription\ExemptRequest;
use App\Http\Requests\MissionSubscription\UpdateRequest;
use App\Http\Resources\MissionSubscription\Resource;
use App\Jobs\MissionSubscription\CreateJob;
use App\Jobs\MissionSubscription\ExemptJob;
use App\Jobs\MissionSubscription\RemoveExemptionJob;
use App\Jobs\MissionSubscription\UpdateJob;
use App\Models\MissionSubscription;
use Spatie\QueryBuilder\QueryBuilder;

class MissionSubscriptionController extends Controller
{
    protected ?string $modelClass = MissionSubscription::class;

    protected ?string $resourceClass = Resource::class;

    protected string $defaultSort = '-updated_at';

    public function store(CreateRequest $request): Resource
    {
        $validated = $request->validated();

        $missionSubscription = CreateJob::dispatchSync($validated);

        $missionSubscription = QueryBuilder::for(MissionSubscription::class)
            ->allowedIncludes(...MissionSubscription::INCLUDES)
            ->where('ulid', $missionSubscription->ulid)
            ->firstOrFail();

        return new Resource($missionSubscription);
    }

    public function update(UpdateRequest $request, string $ulid): Resource
    {
        $validated = $request->validated();

        UpdateJob::dispatchSync($validated, $ulid);

        return $this->fresh($ulid);
    }

    public function exempt(ExemptRequest $request, string $ulid): Resource
    {
        ExemptJob::dispatchSync($ulid, $request->user()->id, $request->validated('reason'));

        return $this->fresh($ulid);
    }

    public function removeExemption(ExemptRequest $request, string $ulid): Resource
    {
        RemoveExemptionJob::dispatchSync($ulid);

        return $this->fresh($ulid);
    }

    private function fresh(string $ulid): Resource
    {
        $missionSubscription = QueryBuilder::for(MissionSubscription::class)
            ->allowedIncludes(...MissionSubscription::INCLUDES)
            ->where('ulid', $ulid)
            ->firstOrFail();

        return new Resource($missionSubscription);
    }
}

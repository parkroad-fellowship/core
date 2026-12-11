<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\SoulTally\CreateRequest;
use App\Http\Requests\SoulTally\UpdateRequest;
use App\Http\Resources\SoulTally\Resource;
use App\Jobs\SoulTally\CreateJob;
use App\Jobs\SoulTally\UpdateJob;
use App\Models\SoulTally;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

class SoulTallyController extends Controller
{
    protected ?string $modelClass = SoulTally::class;

    protected ?string $resourceClass = Resource::class;

    public function store(CreateRequest $request): JsonResponse
    {
        /** @var SoulTally $tally */
        $tally = CreateJob::dispatchSync($request->validated());

        return $this->showResource($tally->ulid)->response()->setStatusCode(201);
    }

    public function update(UpdateRequest $request, string $ulid): JsonResource
    {
        UpdateJob::dispatchSync($request->validated(), $ulid);

        return $this->showResource($ulid);
    }
}

<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\LedgerEntry\CreateRequest;
use App\Http\Requests\LedgerEntry\GiverPhoneRequest;
use App\Http\Requests\LedgerEntry\UpdateRequest;
use App\Http\Resources\LedgerEntry\Resource;
use App\Jobs\LedgerEntry\CreateJob;
use App\Jobs\LedgerEntry\DeleteJob;
use App\Jobs\LedgerEntry\UpdateGiverPhoneJob;
use App\Jobs\LedgerEntry\UpdateJob;
use App\Models\LedgerEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class LedgerEntryController extends Controller
{
    protected ?string $modelClass = LedgerEntry::class;

    protected ?string $resourceClass = Resource::class;

    public function index(): AnonymousResourceCollection
    {
        $entries = parent::index();

        if (request()->boolean('filter.to_thank')) {
            $entries->additional(['meta' => ['to_thank_count' => LedgerEntry::query()->toThank()->count()]]);
        }

        return $entries;
    }

    public function store(CreateRequest $request): JsonResponse
    {
        $ledgerEntry = CreateJob::dispatchSync([...$request->validated(), 'recorded_by' => $request->user()?->id]);

        return $this->showResource($ledgerEntry->ulid)->response()->setStatusCode(201);
    }

    public function update(UpdateRequest $request, string $ulid): Resource
    {
        UpdateJob::dispatchSync([...$request->validated()], $ulid);

        return $this->showResource($ulid);
    }

    public function updateGiverPhone(GiverPhoneRequest $request, string $ulid): Resource
    {
        UpdateGiverPhoneJob::dispatchSync($ulid, $request->string('giver_phone')->toString());

        return $this->showResource($ulid);
    }

    public function destroy(string $ulid): JsonResponse
    {
        $this->authorize('delete', LedgerEntry::query()->where('ulid', $ulid)->firstOrFail());

        DeleteJob::dispatchSync($ulid);

        return response()->json(null, 204);
    }
}

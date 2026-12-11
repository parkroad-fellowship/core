<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\MissionWrapped\CreateRequest;
use App\Http\Resources\MissionWrapped\Resource;
use App\Jobs\MissionWrapped\CreateJob;
use App\Models\MissionWrapped;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;
use Spatie\QueryBuilder\QueryBuilder;

class MissionWrappedController extends Controller
{
    protected ?string $modelClass = MissionWrapped::class;

    protected ?string $resourceClass = Resource::class;

    /**
     * Without `viewAll`, only the caller's own Wrappeds are listed.
     */
    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', MissionWrapped::class);

        $user = Auth::user();
        $limit = request()->integer('limit', $this->defaultLimit);

        $query = MissionWrapped::query()->when(
            !$user?->can(MissionWrapped::permission('viewAll')),
            function (Builder $query) use ($user): void {
                $member = $user?->member;

                // A user with no member record owns nothing.
                $member === null ? $query->whereKey([]) : $query->where('member_id', $member->id);
            },
        );

        $items = QueryBuilder::for($query)
            ->allowedIncludes(...MissionWrapped::INCLUDES)
            ->allowedFilters(...MissionWrapped::filters())
            ->allowedSorts(...MissionWrapped::SORTS)
            ->defaultSort($this->defaultSort)
            ->simplePaginate($limit > 0 ? min($limit, $this->maxLimit) : $this->defaultLimit);

        return Resource::collection($items);
    }

    public function store(CreateRequest $request): JsonResponse
    {
        /** @var MissionWrapped $wrapped */
        $wrapped = CreateJob::dispatchSync([
            'member_ulid' => $request->string('member_ulid')->toString() ?: (string) $request->user()?->member?->ulid,
            'year' => $request->integer('year'),
            'requested_by' => $request->user()?->id,
        ]);

        return $this->showResource($wrapped->ulid)->response()->setStatusCode(201);
    }
}

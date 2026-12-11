<?php

namespace App\Http\Controllers\API;

use App\Enums\PRFIntegration;
use App\Enums\PRFReportSummaryKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReportSummary\CreateRequest;
use App\Http\Resources\ReportSummary\Resource;
use App\Jobs\ReportSummary\CreateJob;
use App\Models\MissionWrapped;
use App\Models\ReportSummary;
use App\Services\Tenancy\TenantIntegrations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;
use Spatie\QueryBuilder\QueryBuilder;

class ReportSummaryController extends Controller
{
    protected ?string $modelClass = ReportSummary::class;

    protected ?string $resourceClass = Resource::class;

    /**
     * Only summaries of records the user may list: a narrative says what its record says. Every
     * member may list their own Wrapped, so its narratives need the right to see everyone's.
     */
    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', ReportSummary::class);

        $types = [];

        foreach (PRFReportSummaryKind::cases() as $kind) {
            $allowed = $kind === PRFReportSummaryKind::MISSION_WRAPPED
                ? Auth::user()?->can(MissionWrapped::permission('viewAll'))
                : Auth::user()?->can('viewAny', $kind->summarizableClass());

            if ($allowed) {
                $types[] = $kind->morphType()->value;
            }
        }

        $limit = request()->integer('limit', $this->defaultLimit);

        $summaries = QueryBuilder::for(ReportSummary::query()->whereIn('summarizable_type', $types))
            ->allowedFilters(...$this->resolveFilters())
            ->allowedSorts(...ReportSummary::SORTS)
            ->defaultSort($this->defaultSort)
            ->simplePaginate($limit > 0 ? min($limit, $this->maxLimit) : $this->defaultLimit);

        return Resource::collection($summaries);
    }

    public function store(CreateRequest $request, TenantIntegrations $integrations): JsonResponse
    {
        $integrations->require(PRFIntegration::AI);

        // The rules guarantee the type is known and the kind is the one written for it.
        $kind = PRFReportSummaryKind::from($request->safe()->integer('kind'));

        /** @var ReportSummary $summary */
        $summary = CreateJob::dispatchSync([
            'summarizable_type' => $kind->morphType()->value,
            'summarizable_ulid' => $request->safe()->string('summarizable_ulid')->toString(),
            'kind' => $kind->value,
            'requested_by' => $request->user()?->id,
        ]);

        return $this->showResource($summary->ulid)->response()->setStatusCode(201);
    }
}

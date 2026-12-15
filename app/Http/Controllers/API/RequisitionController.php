<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\Requisition\AcceptChargeSuggestionRequest;
use App\Http\Requests\Requisition\ApproveRequest;
use App\Http\Requests\Requisition\CreateRequest;
use App\Http\Requests\Requisition\DiscardChargeSuggestionRequest;
use App\Http\Requests\Requisition\RecallRequest;
use App\Http\Requests\Requisition\RecordDisbursementRequest;
use App\Http\Requests\Requisition\RejectRequest;
use App\Http\Requests\Requisition\RequestReviewRequest;
use App\Http\Requests\Requisition\UpdateRequest;
use App\Http\Resources\Requisition\Resource;
use App\Jobs\Requisition\AcceptChargeSuggestionJob;
use App\Jobs\Requisition\ApproveJob;
use App\Jobs\Requisition\CreateJob;
use App\Jobs\Requisition\DiscardChargeSuggestionJob;
use App\Jobs\Requisition\RecallJob;
use App\Jobs\Requisition\RecordDisbursementJob;
use App\Jobs\Requisition\RejectJob;
use App\Jobs\Requisition\RequestReviewJob;
use App\Jobs\Requisition\UpdateJob;
use App\Models\Requisition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Handles API requests for Requisitions.
 *
 * Requisitions are formal requests for resources, supplies, or services
 * that need approval and financial processing within an accounting event.
 */
class RequisitionController extends Controller
{
    protected ?string $modelClass = Requisition::class;

    protected ?string $resourceClass = Resource::class;

    /**
     * @return Builder<Requisition>
     */
    protected function baseQuery(): Builder
    {
        // The payout is always reported; its account may since have been deleted.
        return Requisition::query()->with([
            'payout.financialAccount' => fn($account) => $account->withTrashed(),
        ]);
    }

    public function index(): AnonymousResourceCollection
    {
        $requisitions = parent::index();

        if (request()->boolean('filter.awaiting_payout')) {
            $requisitions->additional([
                'meta' => ['awaiting_payout_count' => Requisition::query()->awaitingDisbursement()->count()],
            ]);
        }

        return $requisitions;
    }

    public function store(CreateRequest $request): Resource
    {
        $validated = $request->validated();

        $requisition = CreateJob::dispatchSync($validated);

        $requisition = QueryBuilder::for($this->baseQuery())
            ->allowedIncludes(...Requisition::INCLUDES)
            ->where('ulid', $requisition->ulid)
            ->firstOrFail();

        return new Resource($requisition);
    }

    public function update(UpdateRequest $request, string $ulid): Resource
    {
        $validated = $request->validated();

        UpdateJob::dispatchSync($validated, $ulid);

        $requisition = QueryBuilder::for($this->baseQuery())
            ->allowedIncludes(...Requisition::INCLUDES)
            ->where('ulid', $ulid)
            ->firstOrFail();

        return new Resource($requisition);
    }

    public function acceptChargeSuggestion(AcceptChargeSuggestionRequest $request, string $ulid): Resource
    {
        AcceptChargeSuggestionJob::dispatchSync($ulid, $request->validated());

        return $this->withItems($ulid);
    }

    public function discardChargeSuggestion(DiscardChargeSuggestionRequest $request, string $ulid): Resource
    {
        DiscardChargeSuggestionJob::dispatchSync($ulid);

        return $this->withItems($ulid);
    }

    public function requestReview(RequestReviewRequest $request, string $ulid): JsonResponse
    {
        $validated = $request->validated();

        RequestReviewJob::dispatchSync($ulid, $validated, auth()->id());

        return response()->json([
            'message' => 'Review requested successfully',
        ]);
    }

    public function approve(ApproveRequest $request, string $ulid): JsonResponse
    {
        $validated = $request->validated();

        ApproveJob::dispatchSync($ulid, $validated, auth()->id());

        return response()->json([
            'message' => 'Requisition approved successfully',
        ]);
    }

    public function recordDisbursement(RecordDisbursementRequest $request, string $ulid): Resource
    {
        RecordDisbursementJob::dispatchSync($ulid, $request->validated(), $request->user()?->id);

        return $this->withItems($ulid);
    }

    public function reject(RejectRequest $request, string $ulid): JsonResponse
    {
        $validated = $request->validated();

        RejectJob::dispatchSync($ulid, $validated, auth()->id());

        return response()->json([
            'message' => 'Requisition rejected successfully',
        ]);
    }

    public function recall(RecallRequest $request, string $ulid): JsonResponse
    {
        $validated = $request->validated();

        RecallJob::dispatchSync($ulid, $validated, auth()->id());

        return response()->json([
            'message' => 'Requisition recalled successfully',
        ]);
    }

    /**
     * The items are always loaded: `charge_suggestion` is only reported with them.
     */
    private function withItems(string $ulid): Resource
    {
        $requisition = QueryBuilder::for($this->baseQuery())
            ->allowedIncludes(...Requisition::INCLUDES)
            ->with('requisitionItems.expenseCategory')
            ->where('ulid', $ulid)
            ->firstOrFail();

        return new Resource($requisition);
    }
}

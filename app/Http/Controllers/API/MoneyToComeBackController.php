<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\MoneyToComeBack\Resource;
use App\Models\LedgerEntry;
use App\Services\Finance\AccountabilityRow;
use App\Services\Finance\AccountabilityService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MoneyToComeBackController extends Controller
{
    public function __invoke(AccountabilityService $service): AnonymousResourceCollection
    {
        $this->authorize('viewAny', LedgerEntry::class);

        $rows = $service->toComeBack();

        return Resource::collection($rows)->additional([
            'meta' => [
                'count' => $rows->count(),
                'total' => (int) $rows->sum(fn(AccountabilityRow $row) => $row->balance()),
            ],
        ]);
    }
}

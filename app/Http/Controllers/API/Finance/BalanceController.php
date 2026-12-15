<?php

namespace App\Http\Controllers\API\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\BalanceRequest;
use App\Http\Resources\Balance\Resource;
use App\Models\FinancialAccount;
use App\Models\Requisition;

/**
 * What the fellowship holds right now, and how much of it is already spoken for.
 */
class BalanceController extends Controller
{
    public function current(BalanceRequest $request): Resource
    {
        return new Resource(
            FinancialAccount::query()->active()->withBalance()->orderBy('name')->get(),
            (int) Requisition::query()->awaitingDisbursement()->sum('total_amount'),
        );
    }
}

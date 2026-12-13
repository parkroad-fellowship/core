<?php

namespace App\Http\Resources\Balance;

use App\Models\FinancialAccount;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class Resource extends JsonResource
{
    /**
     * @param  Collection<int, FinancialAccount>  $accounts  loaded with their balances
     */
    public function __construct(
        private readonly Collection $accounts,
        private readonly int $approvedNotPaidOut,
    ) {
        parent::__construct($accounts);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'entity' => 'balance',

            'accounts' => $this->accounts
                ->map(fn(FinancialAccount $account): array => [
                    'ulid' => $account->ulid,
                    'name' => $account->name,
                    'type' => $account->type?->value,
                    'balance' => $account->balance,
                ])
                ->values()
                ->all(),
            'total' => (int) $this->accounts->sum(fn(FinancialAccount $account): int => $account->balance),
            'approved_not_paid_out' => $this->approvedNotPaidOut,
            'as_at' => now()->toIso8601String(),
        ];
    }
}

<?php

namespace App\Http\Controllers\API;

use App\Helpers\Utils;
use App\Http\Controllers\Controller;
use App\Http\Requests\GiverLookup\LookupRequest;
use App\Http\Requests\GiverLookup\SearchRequest;
use App\Http\Resources\Giver\Resource;
use App\Models\LedgerEntry;
use App\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Who money came from, going by the phone number on the alert.
 */
class GiverLookupController extends Controller
{
    /**
     * Earlier givers whose name has every word searched for, latest first, one per number.
     */
    public function index(SearchRequest $request): AnonymousResourceCollection
    {
        $words = preg_split('/\s+/', $request->string('search')->trim()->toString(), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $query = LedgerEntry::query()
            ->with('member')
            ->whereNotNull('receipt_number')
            // Refunds and tokens are receipted too, but nobody gave them.
            ->whereNull('refund_id')
            ->whereNull('allocation_entry_id')
            ->whereNotNull('counterparty')
            ->whereNotNull('giver_phone');

        foreach ($words as $word) {
            $query->where('counterparty', 'like', '%' . addcslashes($word, '%_\\') . '%');
        }

        $givers = $query
            ->latest('transacted_on')
            ->latest('id')
            ->limit(200)
            ->get()
            ->filter(fn(LedgerEntry $entry): bool => Utils::toE164($entry->giver_phone) !== null)
            ->unique(fn(LedgerEntry $entry): ?string => Utils::toE164($entry->giver_phone))
            ->take(20)
            ->values();

        return Resource::collection($givers);
    }

    public function lookup(LookupRequest $request): JsonResponse
    {
        $phone = (string) Utils::toE164($request->string('phone')->toString());

        $member = Member::query()
            ->withPhone($phone)
            ->latest('id')
            ->get()
            ->first(fn(Member $member): bool => Utils::toE164($member->phone_number) === $phone);

        $lastReceipt = LedgerEntry::query()
            ->fromPhone($phone)
            ->whereNotNull('receipt_number')
            ->whereNotNull('counterparty')
            ->latest('transacted_on')
            ->latest('id')
            ->get(['id', 'counterparty', 'giver_phone'])
            ->first(fn(LedgerEntry $entry): bool => Utils::toE164($entry->giver_phone) === $phone);

        return response()->json([
            'data' => [
                'member' => $member === null ? null : ['ulid' => $member->ulid, 'full_name' => $member->full_name],
                'last_name_used' => $lastReceipt?->counterparty,
            ],
        ]);
    }
}

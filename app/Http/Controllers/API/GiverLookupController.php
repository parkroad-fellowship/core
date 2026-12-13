<?php

namespace App\Http\Controllers\API;

use App\Helpers\Utils;
use App\Http\Controllers\Controller;
use App\Http\Requests\GiverLookup\LookupRequest;
use App\Models\LedgerEntry;
use App\Models\Member;
use Illuminate\Http\JsonResponse;

/**
 * Who money came from, going by the phone number on the alert.
 */
class GiverLookupController extends Controller
{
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

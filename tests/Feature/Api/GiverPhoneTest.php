<?php

use App\Enums\PRFRole;
use App\Models\LedgerEntry;
use App\Models\Member;
use Database\Seeders\TenantReferenceDataSeeder;

beforeEach(function () {
    new TenantReferenceDataSeeder()->run();
});

describe('giver phone', function () {
    it('is added to an automatically posted line, leaving the member as they were', function () {
        $member = Member::factory()->create(['phone_number' => '0700000001']);
        $entry = LedgerEntry::factory()->create([
            'receipt_number' => 'PRF-2026-000001',
            'source_key' => 'pledge_installment:999',
            'member_id' => $member->id,
            'giver_phone' => null,
        ]);

        actingAsTenantUser()->putJson(route('api.ledger-entries.giver-phone', $entry->ulid), [
            'giver_phone' => '0712345678',
        ])->assertOk()->assertJsonPath('data.giver_phone', '0712345678');

        expect($entry->refresh()->giver_phone)->toBe('0712345678');
        expect($member->refresh()->phone_number)->toBe('0700000001');
    });

    it('refuses a number that cannot be texted', function () {
        $entry = LedgerEntry::factory()->create(['receipt_number' => 'PRF-2026-000002']);

        actingAsTenantUser()->putJson(route('api.ledger-entries.giver-phone', $entry->ulid), [
            'giver_phone' => '12',
        ])->assertJsonValidationErrors('giver_phone');
    });

    it('needs permission to edit the cashbook', function () {
        $entry = LedgerEntry::factory()->create(['receipt_number' => 'PRF-2026-000003']);

        actingAsTenantUser([PRFRole::MEMBER->value])->putJson(route('api.ledger-entries.giver-phone', $entry->ulid), [
            'giver_phone' => '0712345678',
        ])->assertForbidden();
    });
});

describe('previous givers', function () {
    it('finds them by name, once per number, without ids of related records', function () {
        $member = Member::factory()->create();
        foreach (['0712 345 678', '+254712345678'] as $index => $phone) {
            LedgerEntry::factory()->create([
                'receipt_number' => "PRF-2026-00001{$index}",
                'counterparty' => 'John Kamau Doe',
                'giver_phone' => $phone,
                'member_id' => $member->id,
                'transacted_on' => "2026-03-0{$index}",
            ]);
        }
        LedgerEntry::factory()->create([
            'receipt_number' => 'PRF-2026-000020',
            'counterparty' => 'Jane Wanjiru',
            'giver_phone' => '0722000000',
        ]);

        actingAsTenantUser()
            ->getJson(route('api.givers.index', ['search' => 'john doe']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'John Kamau Doe')
            ->assertJsonPath('data.0.phone', '+254712345678')
            ->assertJsonPath('data.0.member.ulid', $member->ulid)
            ->assertJsonMissingPath('data.0.member_ulid');
    });

    it('needs permission to record money', function () {
        actingAsTenantUser([PRFRole::MEMBER->value])->getJson(route('api.givers.index', [
            'search' => 'john',
        ]))->assertForbidden();
    });
});

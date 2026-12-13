<?php

use App\Enums\PRFDeliveryStatus;
use App\Enums\PRFFinancialAccountType;
use App\Enums\PRFReceiptChannel;
use App\Jobs\LedgerEntry\CreateJob as CreateLedgerEntryJob;
use App\Jobs\ReceiptDelivery\CreateJob as CreateReceiptDeliveryJob;
use App\Jobs\ReceiptDelivery\DeliverJob;
use App\Jobs\Refund\CreateJob as CreateRefundJob;
use App\Models\AccountingEvent;
use App\Models\AllocationEntry;
use App\Models\LedgerEntry;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Pledge;
use App\Models\ReceiptDelivery;
use App\Services\Finance\ChartOfAccounts;
use App\Services\Finance\Ledger;
use App\Services\Finance\ReceiptDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->chart = app(ChartOfAccounts::class);
    $this->cash = $this->chart->account(PRFFinancialAccountType::CASH);
    $this->income = $this->chart->category('income.member_contribution');
});

function phoneGift(array $overrides = []): LedgerEntry
{
    $chart = app(ChartOfAccounts::class);

    return CreateLedgerEntryJob::dispatchSync([
        'financial_account_ulid' => $chart->account(PRFFinancialAccountType::CASH)->ulid,
        'ledger_category_ulid' => $chart->category('income.member_contribution')->ulid,
        'amount' => 1_000,
        'transacted_on' => '2026-03-02',
        'counterparty' => 'Jane Giver',
        ...$overrides,
    ]);
}

/**
 * @return array<string, mixed>
 */
function receivedPayload(array $overrides = []): array
{
    return [
        'financial_account_ulid' => test()->cash->ulid,
        'ledger_category_ulid' => test()->income->ulid,
        'amount' => 500,
        'transacted_on' => '2026-03-02',
        ...$overrides,
    ];
}

it('finds a member by any stored phone format', function (string $stored) {
    $member = Member::factory()->create(['phone_number' => $stored]);

    actingAsTenantUser()
        ->getJson(route('api.givers.lookup', ['phone' => '0712345678']))
        ->assertOk()
        ->assertJsonPath('data.member.ulid', $member->ulid)
        ->assertJsonPath('data.member.full_name', $member->fresh()->full_name);
})->with(['+254712345678', '254712345678', '0712 345 678', '0712-345-678', '712345678', '0712 345 678 ext. 123']);

it('falls back to the name on the last receipt from that number', function () {
    phoneGift(['counterparty' => 'Old Name', 'giver_phone' => '0712345678', 'transacted_on' => '2026-01-05']);
    phoneGift(['counterparty' => 'New Name', 'giver_phone' => '0712 345 678', 'transacted_on' => '2026-02-05']);

    actingAsTenantUser()
        ->getJson(route('api.givers.lookup', ['phone' => '+254712345678']))
        ->assertOk()
        ->assertJsonPath('data.member', null)
        ->assertJsonPath('data.last_name_used', 'New Name');
});

it('finds the name on a receipt whose phone has an extension', function () {
    phoneGift(['counterparty' => 'Old Name', 'giver_phone' => '0712345678', 'transacted_on' => '2026-01-05']);
    phoneGift([
        'counterparty' => 'New Name',
        'giver_phone' => '0712 345 678 ext. 123',
        'transacted_on' => '2026-02-05',
    ]);

    actingAsTenantUser()
        ->getJson(route('api.givers.lookup', ['phone' => '0712345678']))
        ->assertOk()
        ->assertJsonPath('data.last_name_used', 'New Name');
});

it('returns nothing for a number never seen', function () {
    phoneGift(['giver_phone' => '0712345678']);

    actingAsTenantUser()
        ->getJson(route('api.givers.lookup', ['phone' => '0799000111']))
        ->assertOk()
        ->assertExactJson(['data' => ['member' => null, 'last_name_used' => null]]);
});

it('does not find another tenant\'s member or giver', function () {
    $tenantA = createOrGetTenant();
    Member::factory()->create(['phone_number' => '0712345678']);
    phoneGift(['giver_phone' => '0712345678']);
    $tenantB = createTenant();
    $treasurerB = tenantUser($tenantB);

    $this
        ->actingAs($treasurerB)
        ->withHeaders(tenantHeaders($tenantB))
        ->getJson(route('api.givers.lookup', ['phone' => '0712345678']))
        ->assertOk()
        ->assertExactJson(['data' => ['member' => null, 'last_name_used' => null]]);

    expect($tenantA->id)->not->toBe($tenantB->id);
});

it('refuses a giver lookup from someone who cannot record money', function () {
    actingAsTenantUser(['member'])->getJson(route('api.givers.lookup', ['phone' => '0712345678']))->assertForbidden();
});

it('prepares the thank-you when asked for', function () {
    $entry = phoneGift(['giver_phone' => '0712345678']);
    $treasurer = actingAsTenantUser();

    $thankYou = $treasurer
        ->getJson(route('api.ledger-entries.show', ['ulid' => $entry->ulid, 'include' => 'thankYou']))
        ->assertOk()
        ->json('data.thank_you');

    expect($thankYou['text'])
        ->toContain($entry->receipt_number)
        ->and($thankYou['whatsapp_url'])
        ->toStartWith('https://wa.me/254712345678?text=')
        ->and($thankYou['sms_url'])
        ->toBe('sms:+254712345678?body=' . rawurlencode($thankYou['text']));

    $treasurer
        ->getJson(route('api.ledger-entries.show', ['ulid' => $entry->ulid]))
        ->assertOk()
        ->assertJsonMissingPath('data.thank_you');
});

it('prepares the thank-you when the include comes as a list', function () {
    $entry = phoneGift(['giver_phone' => '0712345678']);

    actingAsTenantUser()
        ->getJson(route('api.ledger-entries.show', ['ulid' => $entry->ulid, 'include' => ['thankYou']]))
        ->assertOk()
        ->assertJsonPath('data.thank_you.text', fn(string $text): bool => str_contains($text, $entry->receipt_number));
});

it('lists the givers still to thank with their count', function () {
    $waiting = phoneGift();
    $thanked = phoneGift();
    ReceiptDelivery::factory()->create(['ledger_entry_id' => $thanked->id]);
    CreateLedgerEntryJob::dispatchSync([
        'financial_account_ulid' => $this->cash->ulid,
        'ledger_category_ulid' => $this->chart->category('expense.other')->ulid,
        'amount' => 100,
    ]);

    actingAsTenantUser()
        ->getJson(route('api.ledger-entries.index', ['filter' => ['to_thank' => 1]]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $waiting->ulid)
        ->assertJsonPath('meta.to_thank_count', 1);
});

it('leaves a token handed over with a refund off the to-thank list', function () {
    $event = AccountingEvent::factory()->create();
    AllocationEntry::factory()->for($event)->token(300)->create();

    CreateRefundJob::dispatchSync([
        'accounting_event_ulid' => $event->ulid,
        'amount' => 500,
        'confirmation_message' => 'QWE123 Confirmed',
    ]);

    expect(LedgerEntry::query()->where('accounting_event_id', $event->id)->whereNotNull('receipt_number')->count())
        ->toBe(1)
        ->and(LedgerEntry::query()->toThank()->count())
        ->toBe(0);
});

it('leaves a token posted straight from the event off the to-thank list', function () {
    $token = AllocationEntry::factory()->token(300)->create();

    $line = app(Ledger::class)->postToken($token, $this->cash);

    expect($line->receipt_number)->not->toBeNull();

    actingAsTenantUser()
        ->getJson(route('api.ledger-entries.index', ['filter' => ['to_thank' => 1]]))
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('works out the year to date once for several thank-yous in a request', function () {
    $entries = [phoneGift(), phoneGift(), phoneGift()];
    app()->forgetScopedInstances();
    DB::flushQueryLog();
    DB::enableQueryLog();

    foreach ($entries as $entry) {
        app(ReceiptDocument::class)->whatsAppText($entry);
    }

    $totals = collect(DB::getQueryLog())->filter(fn(array $query) => str_contains($query['query'], 'course_members'));
    DB::disableQueryLog();

    expect($totals)->toHaveCount(1);
});

it('keeps a giver on the to-thank list when the send failed', function () {
    $entry = phoneGift();
    ReceiptDelivery::factory()->create(['ledger_entry_id' => $entry->id, 'status' => PRFDeliveryStatus::FAILED]);

    expect(LedgerEntry::query()->toThank()->count())->toBe(1);
});

it('refuses to list the cashbook for a user without permissions', function () {
    actingAsTenantUser([])->getJson(route('api.ledger-entries.index'))->assertForbidden();
});

test('a giver drops off the to-thank list once a delivery is recorded', function () {
    $entry = phoneGift(['giver_phone' => '0712345678']);
    expect(LedgerEntry::query()->toThank()->count())->toBe(1);

    actingAsTenantUser()->postJson(route('api.receipt-deliveries.store'), [
        'ledger_entry_ulid' => $entry->ulid,
        'channel' => PRFReceiptChannel::SMS->value,
        'on_device' => true,
    ])->assertCreated()->assertJsonPath('data.status', PRFDeliveryStatus::LINK_READY->value);

    expect(LedgerEntry::query()->toThank()->count())->toBe(0);
});

it('does not send through the gateway for an on-device SMS', function () {
    $entry = phoneGift(['giver_phone' => '0712345678']);
    Queue::fake();

    $delivery = CreateReceiptDeliveryJob::dispatchSync([
        'ledger_entry_ulid' => $entry->ulid,
        'channel' => PRFReceiptChannel::SMS->value,
        'on_device' => true,
    ]);

    Queue::assertNotPushed(DeliverJob::class);
    expect($delivery->share_url)->toStartWith('sms:+254712345678?body=');
});

it('answers a missing contact with no_contact', function () {
    $entry = phoneGift();

    actingAsTenantUser()->postJson(route('api.receipt-deliveries.store'), [
        'ledger_entry_ulid' => $entry->ulid,
        'channel' => PRFReceiptChannel::SMS->value,
        'on_device' => true,
    ])->assertUnprocessable()->assertJsonPath('code', 'no_contact');
});

it('answers an unreadable stored number with no_contact', function (PRFReceiptChannel $channel, bool $onDevice) {
    $entry = phoneGift(['giver_phone' => 'not a number']);

    actingAsTenantUser()->postJson(route('api.receipt-deliveries.store'), [
        'ledger_entry_ulid' => $entry->ulid,
        'channel' => $channel->value,
        'on_device' => $onDevice,
    ])->assertUnprocessable()->assertJsonPath('code', 'no_contact');

    expect(ReceiptDelivery::query()->count())->toBe(0);
})->with([
    'sms' => [PRFReceiptChannel::SMS, true],
    'whatsapp' => [PRFReceiptChannel::WHATSAPP, false],
]);

it('validates the recipient for the channel', function (PRFReceiptChannel $channel, string $recipient) {
    $entry = phoneGift();

    actingAsTenantUser()->postJson(route('api.receipt-deliveries.store'), [
        'ledger_entry_ulid' => $entry->ulid,
        'channel' => $channel->value,
        'recipient' => $recipient,
    ])->assertUnprocessable()->assertJsonValidationErrors('recipient');
})->with([
    'email' => [PRFReceiptChannel::EMAIL, '0712345678'],
    'sms' => [PRFReceiptChannel::SMS, 'jane@example.com'],
    'whatsapp' => [PRFReceiptChannel::WHATSAPP, '123'],
]);

it('refuses an inactive account or category', function (string $field, string $property) {
    $this->{$property}->update(['is_active' => false]);

    actingAsTenantUser()
        ->postJson(route('api.ledger-entries.store'), receivedPayload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    ['financial_account_ulid', 'cash'],
    ['ledger_category_ulid',   'income'],
]);

it('refuses a pledge together with a membership', function () {
    actingAsTenantUser()
        ->postJson(
            route('api.ledger-entries.store'),
            receivedPayload([
                'pledge_ulid' => Pledge::factory()->create()->ulid,
                'membership_ulid' => Membership::factory()->create()->ulid,
            ]),
        )
        ->assertUnprocessable()
        ->assertJsonValidationErrors('pledge_ulid');
});

it('refuses a membership on a category that is not income', function () {
    actingAsTenantUser()
        ->postJson(
            route('api.ledger-entries.store'),
            receivedPayload([
                'ledger_category_ulid' => $this->chart->category('expense.other')->ulid,
                'membership_ulid' => Membership::factory()->create()->ulid,
            ]),
        )
        ->assertUnprocessable()
        ->assertJsonValidationErrors('membership_ulid');
});

<?php

use App\Enums\PRFEntryType;
use App\Enums\PRFEventType;
use App\Enums\PRFMorphType;
use App\Enums\PRFPaymentMethod;
use App\Enums\PRFResponsibleDesk;
use App\Enums\PRFTransactionType;
use App\Models\AccountingEvent;
use App\Models\AccountTransfer;
use App\Models\AllocationEntry;
use App\Models\ClassGroup;
use App\Models\ContactType;
use App\Models\DebriefNote;
use App\Models\EventSubscription;
use App\Models\ExpenseCategory;
use App\Models\FinancialAccount;
use App\Models\LedgerCategory;
use App\Models\LedgerEntry;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionGroundSuggestion;
use App\Models\MissionOfflineMember;
use App\Models\MissionQuestion;
use App\Models\MissionSession;
use App\Models\MissionSubscription;
use App\Models\MissionType;
use App\Models\PaymentInstruction;
use App\Models\Pledge;
use App\Models\PrayerPrompt;
use App\Models\PrayerRequest;
use App\Models\PrayerResponse;
use App\Models\PRFEvent;
use App\Models\Refund;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use App\Models\School;
use App\Models\SchoolContact;
use App\Models\SchoolTerm;
use App\Models\Soul;
use App\Models\Speaker;
use App\Models\StudentEnquiry;
use App\Models\StudentEnquiryReply;
use Illuminate\Support\Facades\Http;

beforeEach(fn() => Http::fake());

function clientULID(): string
{
    return strtolower((string) str()->ulid());
}

/**
 * Each case is [store route, model, payload builder]. Payloads are built inside the test, once the
 * tenant exists.
 */
dataset('create routes', [
    'requisitions' => [
        'api.requisitions.store',
        Requisition::class,
        fn() => [
            'member_ulid' => Member::factory()->create()->ulid,
            'accounting_event_ulid' => AccountingEvent::factory()->create()->ulid,
            'requisition_date' => now()->toDateString(),
            'responsible_desk' => PRFResponsibleDesk::MISSIONS_DESK->value,
            'remarks' => 'Fuel',
        ],
    ],
    'requisition items' => [
        'api.requisition-items.store',
        RequisitionItem::class,
        fn() => [
            'requisition_ulid' => Requisition::factory()->create()->ulid,
            'expense_category_ulid' => ExpenseCategory::factory()->create()->ulid,
            'item_name' => 'Fuel',
            'unit_price' => 500,
            'quantity' => 2,
        ],
    ],
    'payment instructions' => [
        'api.payment-instructions.store',
        PaymentInstruction::class,
        fn() => [
            'requisition_ulid' => Requisition::factory()->create()->ulid,
            'payment_method' => PRFPaymentMethod::MPESA->value,
            'recipient_name' => 'Jane',
            'mpesa_phone_number' => 254712345678,
        ],
    ],
    'allocation entries' => [
        'api.allocation-entries.store',
        AllocationEntry::class,
        fn() => [
            'accounting_event_ulid' => AccountingEvent::factory()->create()->ulid,
            'expense_category_ulid' => ExpenseCategory::factory()->create()->ulid,
            'member_ulid' => Member::factory()->create()->ulid,
            'entry_type' => PRFEntryType::DEBIT->value,
            'charge_type' => PRFTransactionType::cases()[0]->value,
            'charge' => 0,
            'unit_cost' => 100,
            'quantity' => 1,
            'confirmation_message' => 'TA45ZSLTTX',
            'narration' => 'Fuel',
        ],
    ],
    'missions' => [
        'api.missions.store',
        Mission::class,
        fn() => [
            'school_term_ulid' => SchoolTerm::factory()->create()->ulid,
            'mission_type_ulid' => MissionType::factory()->create()->ulid,
            'school_ulid' => School::factory()->create()->ulid,
            'start_date' => now()->addWeek()->toDateString(),
            'end_date' => now()->addWeek()->toDateString(),
            'start_time' => '08:00',
            'end_time' => '16:00',
        ],
    ],
    'mission sessions' => [
        'api.mission-sessions.store',
        MissionSession::class,
        fn() => [
            'mission_ulid' => Mission::factory()->create()->ulid,
            'facilitator_ulid' => Member::factory()->create()->ulid,
            'starts_at' => now()->addWeek()->toDateTimeString(),
            'ends_at' => now()->addWeek()->addHour()->toDateTimeString(),
            'notes' => 'Opening session',
        ],
    ],
    'debrief notes' => [
        'api.debrief-notes.store',
        DebriefNote::class,
        fn() => [
            'mission_ulid' => Mission::factory()->create()->ulid,
            'note' => 'It went well',
        ],
    ],
    'souls' => [
        'api.souls.store',
        Soul::class,
        fn() => [
            'mission_ulid' => Mission::factory()->create()->ulid,
            'class_group_ulid' => ClassGroup::factory()->create()->ulid,
            'full_name' => 'John Doe',
        ],
    ],
    'mission questions' => [
        'api.mission-questions.store',
        MissionQuestion::class,
        fn() => [
            'mission_ulid' => Mission::factory()->create()->ulid,
            'question' => 'Why?',
        ],
    ],
    'mission subscriptions' => [
        'api.mission-subscriptions.store',
        MissionSubscription::class,
        fn() => [
            'mission_ulid' => Mission::factory()->create()->ulid,
            'member_ulid' => Member::factory()->create()->ulid,
        ],
    ],
    'guests' => [
        'api.mission-offline-members.store',
        MissionOfflineMember::class,
        fn() => [
            'mission_ulid' => Mission::factory()->create()->ulid,
            'name' => 'Guest',
        ],
    ],
    'schools' => [
        'api.schools.store',
        School::class,
        fn() => [
            'name' => 'Chongoria Girls',
            'address' => 'Chogoria',
            'latitude' => -0.23,
            'longitude' => 37.63,
        ],
    ],
    'contacts' => [
        'api.school-contacts.store',
        SchoolContact::class,
        fn() => [
            'school_ulid' => School::factory()->create()->ulid,
            'contact_type_ulid' => ContactType::factory()->create()->ulid,
            'name' => 'Teacher',
            'phone' => '0712345678',
        ],
    ],
    'members' => [
        'api.members.store',
        Member::class,
        function () {
            usePersonalEmail();

            return [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'phone_number' => '0712345678',
                'personal_email' => 'jane.doe@example.com',
            ];
        },
    ],
    'speakers' => ['api.speakers.store', Speaker::class, fn() => ['name' => 'Speaker']],
    'activities' => [
        'api.events.store',
        PRFEvent::class,
        fn() => [
            'name' => 'Prayer night',
            'description' => 'Monthly prayers',
            'start_date' => now()->addWeek()->toDateString(),
            'start_time' => '18:00',
            'end_date' => now()->addWeek()->toDateString(),
            'end_time' => '20:00',
            'responsible_desk' => PRFResponsibleDesk::PRAYER_DESK->value,
            'event_type' => PRFEventType::LEADERSHIP->value,
        ],
    ],
    'refunds' => [
        'api.refunds.store',
        Refund::class,
        fn() => [
            'accounting_event_ulid' => AccountingEvent::factory()->create()->ulid,
            'amount' => 500,
            'confirmation_message' => 'TA45ZSLTTX',
        ],
    ],
    'event subscriptions' => [
        'api.event-subscriptions.store',
        EventSubscription::class,
        fn() => [
            'event_ulid' => PRFEvent::factory()->create()->ulid,
            'member_ulid' => Member::factory()->create()->ulid,
            'number_of_attendees' => 1,
        ],
    ],
    'prayer requests' => [
        'api.prayer-requests.store',
        PrayerRequest::class,
        fn() => [
            'member_ulid' => Member::factory()->create()->ulid,
            'description' => 'Exams',
        ],
    ],
    'prayer responses' => [
        'api.prayer-responses.store',
        PrayerResponse::class,
        fn() => [
            'prayer_prompt_ulid' => PrayerPrompt::factory()->create()->ulid,
            'member_ulid' => Member::factory()->create()->ulid,
        ],
    ],
    'ground suggestions' => [
        'api.mission-ground-suggestions.store',
        MissionGroundSuggestion::class,
        fn() => [
            'suggestor_ulid' => Member::factory()->create()->ulid,
            'name' => 'Chongoria Girls',
            'contact_person' => 'Teacher',
            'contact_number' => '0712345678',
        ],
    ],
    'enquiry replies' => [
        'api.student-enquiry-replies.store',
        StudentEnquiryReply::class,
        fn() => [
            'student_enquiry_ulid' => StudentEnquiry::factory()->create()->ulid,
            'commentorable_ulid' => Member::factory()->create()->ulid,
            'commentorable_type' => PRFMorphType::MEMBER->value,
            'content' => 'Hello',
        ],
    ],
    'tokens of appreciation' => [
        'api.allocation-entries.add-token',
        AllocationEntry::class,
        fn() => [
            'accounting_event_ulid' => AccountingEvent::factory()->create()->ulid,
            'member_ulid' => Member::factory()->create()->ulid,
            'entry_type' => PRFEntryType::CREDIT->value,
            'unit_cost' => 500,
            'confirmation_message' => 'Cash',
            'narration' => 'From the school patron',
        ],
    ],
    'ledger entries' => [
        'api.ledger-entries.store',
        LedgerEntry::class,
        fn() => [
            'financial_account_ulid' => FinancialAccount::factory()->create()->ulid,
            'ledger_category_ulid' => LedgerCategory::factory()->create()->ulid,
            'amount' => 100,
            'transacted_on' => now()->toDateString(),
        ],
    ],
    'account transfers' => [
        'api.account-transfers.store',
        AccountTransfer::class,
        fn() => [
            'from_financial_account_ulid' => FinancialAccount::factory()->create()->ulid,
            'to_financial_account_ulid' => FinancialAccount::factory()->create()->ulid,
            'amount' => 1_000,
            'transferred_on' => now()->toDateString(),
        ],
    ],
]);

it('keeps the ulid the app sent', function (string $route, string $model, Closure $payload) {
    $client = actingAsTenantUser();
    $ulid = clientULID();

    $client->postJson(route($route), [
        'ulid' => $ulid,
        ...$payload(),
    ])->assertSuccessful()->assertJsonPath('data.ulid', $ulid);

    expect($model::query()->where('ulid', $ulid)->exists())->toBeTrue();
})->with('create routes');

it('refuses a ulid already used', function (string $route, string $model, Closure $payload) {
    $client = actingAsTenantUser();
    $ulid = clientULID();
    $data = ['ulid' => $ulid, ...$payload()];

    $client->postJson(route($route), $data)->assertSuccessful();

    $client->postJson(route($route), $data)->assertJsonValidationErrors('ulid');

    expect($model::query()->where('ulid', $ulid)->count())->toBe(1);
})->with('create routes');

it('a child can name a parent created with a client ulid', function () {
    $client = actingAsTenantUser();
    $requisition = clientULID();

    $client->postJson(route('api.requisitions.store'), [
        'ulid' => $requisition,
        'member_ulid' => Member::factory()->create()->ulid,
        'accounting_event_ulid' => AccountingEvent::factory()->create()->ulid,
        'requisition_date' => now()->toDateString(),
        'responsible_desk' => PRFResponsibleDesk::MISSIONS_DESK->value,
        'remarks' => 'Fuel',
    ])->assertSuccessful();

    $client->postJson(route('api.requisition-items.store'), [
        'ulid' => clientULID(),
        'requisition_ulid' => $requisition,
        'expense_category_ulid' => ExpenseCategory::factory()->create()->ulid,
        'item_name' => 'Fuel',
        'unit_price' => 500,
        'quantity' => 2,
    ])->assertSuccessful();

    expect(Requisition::query()->where('ulid', $requisition)->sole()->total_amount)->toEqual(1_000);
});

it('keeps the ulid on a payment recorded against a pledge', function () {
    $client = actingAsTenantUser();
    $ulid = clientULID();

    $client->postJson(route('api.ledger-entries.store'), [
        'ulid' => $ulid,
        'pledge_ulid' => Pledge::factory()->create()->ulid,
        'financial_account_ulid' => FinancialAccount::factory()->create()->ulid,
        'ledger_category_ulid' => LedgerCategory::factory()->create()->ulid,
        'amount' => 100,
        'transacted_on' => now()->toDateString(),
    ])->assertCreated()->assertJsonPath('data.ulid', $ulid);
});

it('gives a restored subscription the ulid the app sent', function () {
    $client = actingAsTenantUser();
    $subscription = MissionSubscription::factory()->create(['mission_id' => Mission::factory()->create()->id]);
    $subscription->delete();
    $ulid = clientULID();

    $client->postJson(route('api.mission-subscriptions.store'), [
        'ulid' => $ulid,
        'mission_ulid' => $subscription->mission->ulid,
        'member_ulid' => $subscription->member->ulid,
    ])->assertSuccessful()->assertJsonPath('data.ulid', $ulid);
});

it('restores a deleted subscription sent again with its own ulid', function () {
    $client = actingAsTenantUser();
    $data = [
        'mission_ulid' => Mission::factory()->create()->ulid,
        'member_ulid' => Member::factory()->create()->ulid,
    ];
    $ulid = $client->postJson(route('api.mission-subscriptions.store'), $data)->json('data.ulid');
    MissionSubscription::query()->where('ulid', $ulid)->sole()->delete();

    $client->postJson(route('api.mission-subscriptions.store'), [
        'ulid' => $ulid,
        ...$data,
    ])->assertSuccessful()->assertJsonPath('data.ulid', $ulid);

    expect(MissionSubscription::query()->withTrashed()->where('ulid', $ulid)->sole()->trashed())->toBeFalse();
});

it('gives a restored event subscription the ulid the app sent', function () {
    $client = actingAsTenantUser();
    $data = [
        'event_ulid' => PRFEvent::factory()->create()->ulid,
        'member_ulid' => Member::factory()->create()->ulid,
        'number_of_attendees' => 1,
    ];
    $first = $client->postJson(route('api.event-subscriptions.store'), $data)->json('data.ulid');
    EventSubscription::query()->where('ulid', $first)->sole()->delete();
    $ulid = clientULID();

    $client->postJson(route('api.event-subscriptions.store'), [
        'ulid' => $ulid,
        ...$data,
    ])->assertSuccessful()->assertJsonPath('data.ulid', $ulid);
});

it('restores a deleted event subscription sent again with its own ulid', function () {
    $client = actingAsTenantUser();
    $data = [
        'event_ulid' => PRFEvent::factory()->create()->ulid,
        'member_ulid' => Member::factory()->create()->ulid,
        'number_of_attendees' => 1,
    ];
    $ulid = $client->postJson(route('api.event-subscriptions.store'), $data)->json('data.ulid');
    EventSubscription::query()->where('ulid', $ulid)->sole()->delete();

    $client->postJson(route('api.event-subscriptions.store'), [
        'ulid' => $ulid,
        ...$data,
    ])->assertSuccessful()->assertJsonPath('data.ulid', $ulid);

    expect(EventSubscription::query()->withTrashed()->where('ulid', $ulid)->sole()->trashed())->toBeFalse();
});

it("refuses another subscription's ulid when restoring an event subscription", function () {
    $client = actingAsTenantUser();
    $taken = EventSubscription::factory()->create([
        'prf_event_id' => PRFEvent::factory()->create()->id,
        'member_id' => Member::factory()->create()->id,
    ])->ulid;
    $data = [
        'event_ulid' => PRFEvent::factory()->create()->ulid,
        'member_ulid' => Member::factory()->create()->ulid,
        'number_of_attendees' => 1,
    ];
    $first = $client->postJson(route('api.event-subscriptions.store'), $data)->json('data.ulid');
    EventSubscription::query()->where('ulid', $first)->sole()->delete();

    $client->postJson(route('api.event-subscriptions.store'), [
        'ulid' => $taken,
        ...$data,
    ])->assertJsonValidationErrors('ulid');
});

it('keeps the ulid of a school when an update sends another', function () {
    $client = actingAsTenantUser();
    $school = School::factory()->create();

    $client
        ->putJson(route('api.schools.update', ['ulid' => $school->ulid]), [
            'ulid' => clientULID(),
            'name' => 'Chongoria Girls',
            'address' => 'Chogoria',
            'latitude' => -0.23,
            'longitude' => 37.63,
        ])
        ->assertOk()
        ->assertJsonPath('data.ulid', $school->ulid);

    expect($school->fresh()->name)->toBe('Chongoria Girls');
});

it('keeps the ulid of a school contact when an update sends another', function () {
    $client = actingAsTenantUser();
    $contact = SchoolContact::factory()->create();

    $client
        ->putJson(route('api.school-contacts.update', ['ulid' => $contact->ulid]), [
            'ulid' => clientULID(),
            'school_ulid' => School::factory()->create()->ulid,
            'contact_type_ulid' => ContactType::factory()->create()->ulid,
            'name' => 'Teacher',
            'phone' => '0712345678',
        ])
        ->assertOk()
        ->assertJsonPath('data.ulid', $contact->ulid);

    expect($contact->fresh()->name)->toBe('Teacher');
});

it('keeps the notes sent with a ground suggestion', function () {
    actingAsTenantUser()->postJson(route('api.mission-ground-suggestions.store'), [
        'suggestor_ulid' => Member::factory()->create()->ulid,
        'name' => 'Chongoria Girls',
        'contact_person' => 'Teacher',
        'contact_number' => '0712345678',
        'notes' => 'Boarding school',
    ])->assertSuccessful();

    expect(MissionGroundSuggestion::query()->sole()->notes)->toBe('Boarding school');
});

it('refuses an uppercase ulid', function () {
    actingAsTenantUser()->postJson(route('api.speakers.store'), [
        'ulid' => strtoupper(clientULID()),
        'name' => 'Speaker',
    ])->assertJsonValidationErrors('ulid');
});

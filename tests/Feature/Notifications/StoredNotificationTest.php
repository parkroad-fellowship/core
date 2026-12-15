<?php

use App\Enums\PRFMemberEmailMode;
use App\Models\AccountingEvent;
use App\Models\EventSubscription;
use App\Models\FinancialReport;
use App\Models\LedgerEntry;
use App\Models\LedgerImport;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionGroundSuggestion;
use App\Models\MissionSession;
use App\Models\MissionSubscription;
use App\Models\MissionWrapped;
use App\Models\Pledge;
use App\Models\PrayerRequest;
use App\Models\PRFEvent;
use App\Models\Requisition;
use App\Models\StudentEnquiry;
use App\Models\StudentEnquiryReply;
use App\Notifications\AccountingEvent\AccountingEventCreatedNotification;
use App\Notifications\AccountingEvent\AccountingEventFinancialsReadyNotification;
use App\Notifications\Concerns\StoresWithTarget;
use App\Notifications\EventSubscription\EventSubscriptionCreatedNotification;
use App\Notifications\FinancialReport\FinancialReportFailedNotification;
use App\Notifications\FinancialReport\FinancialReportReadyNotification;
use App\Notifications\LedgerEntry\LedgerEntryReceiptedNotification;
use App\Notifications\LedgerImport\LedgerImportCompletedNotification;
use App\Notifications\Member\MemberCredentialsIssuedNotification;
use App\Notifications\Member\MemberSignInInvitedNotification;
use App\Notifications\Mission\MissionApprovedNotification;
use App\Notifications\Mission\MissionCancelledNotification;
use App\Notifications\Mission\MissionDayNudgeNotification;
use App\Notifications\Mission\MissionExecutiveSummariesReportNotification;
use App\Notifications\Mission\MissionFollowUpNotification;
use App\Notifications\Mission\MissionMorningDigestNotification;
use App\Notifications\Mission\MissionPostponedNotification;
use App\Notifications\Mission\MissionScheduleReminderNotification;
use App\Notifications\Mission\MissionServicedNotification;
use App\Notifications\Mission\MissionWhatsAppGroupLinkedNotification;
use App\Notifications\MissionGroundSuggestion\MissionGroundSuggestionReceivedNotification;
use App\Notifications\MissionSession\MissionSessionAddedNotification;
use App\Notifications\MissionSession\SessionsFilledByAINotification;
use App\Notifications\MissionSubscription\CourseworkMissingNotification;
use App\Notifications\MissionSubscription\HeldApplicationClearedNotification;
use App\Notifications\MissionSubscription\MissionSubscriptionReceivedNotification;
use App\Notifications\MissionSubscription\MissionSubscriptionStatusChangedNotification;
use App\Notifications\MissionSubscription\SubscriptionExemptedNotification;
use App\Notifications\MissionWrapped\MissionWrappedReadyNotification;
use App\Notifications\Pledge\PledgeDueNotification;
use App\Notifications\PrayerRequest\PrayerRequestReceivedNotification;
use App\Notifications\PRFEvent\PRFEventAnnouncedNotification;
use App\Notifications\Requisition\RequisitionApprovedNotification;
use App\Notifications\Requisition\RequisitionPaidOutNotification;
use App\Notifications\Requisition\RequisitionRecalledNotification;
use App\Notifications\Requisition\RequisitionRejectedNotification;
use App\Notifications\Requisition\RequisitionReviewRequestedNotification;
use App\Notifications\StudentEnquiry\StudentEnquiryCreatedNotification;
use App\Notifications\StudentEnquiryReply\StudentEnquiryReplyCreatedNotification;
use App\Notifications\Tenant\TenantProvisionedNotification;
use Filament\Facades\Filament;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(function () {
    // Model observers send their own notifications while the fixtures are made.
    Notification::fake();
    Filament::setCurrentPanel('admin');
});

/**
 * @return array{kind: string, ulids: array<string, string>}
 */
function expectedTarget(string $kind, array $ulids): array
{
    return ['kind' => $kind, 'ulids' => $ulids];
}

function requisitionCase(string $class, mixed ...$arguments): array
{
    $requisition = Requisition::factory()->create();

    return [
        new $class($requisition, ...$arguments),
        expectedTarget('requisition', [
            'requisition' => $requisition->ulid,
            'accounting_event' => $requisition->accountingEvent->ulid,
            'mission' => $requisition->accountingEvent->accountingEventable->ulid,
        ]),
    ];
}

function missionCase(string $class, mixed ...$arguments): array
{
    $mission = Mission::factory()->create();

    return [new $class($mission, ...$arguments), expectedTarget('mission', ['mission' => $mission->ulid])];
}

function subscriptionCase(string $class, mixed ...$arguments): array
{
    $subscription = MissionSubscription::factory()->create();

    return [
        new $class($subscription, ...$arguments),
        expectedTarget('mission_subscription', [
            'mission_subscription' => $subscription->ulid,
            'mission' => $subscription->mission->ulid,
        ]),
    ];
}

/**
 * Each case returns [notification, expected target].
 *
 * @return array<class-string, array{Closure}>
 */
function storedNotificationCases(): array
{
    return [
        AccountingEventCreatedNotification::class => [function () {
            $event = AccountingEvent::factory()->create();

            return [
                new AccountingEventCreatedNotification($event),
                expectedTarget('mission', ['mission' => $event->accountingEventable->ulid]),
            ];
        }],
        AccountingEventFinancialsReadyNotification::class => [function () {
            $event = AccountingEvent::factory()->create();

            return [
                new AccountingEventFinancialsReadyNotification($event, 'report.xlsx'),
                expectedTarget('mission', ['mission' => $event->accountingEventable->ulid]),
            ];
        }],
        EventSubscriptionCreatedNotification::class => [function () {
            $event = PRFEvent::factory()->create();
            $subscription = EventSubscription::query()->create([
                'prf_event_id' => $event->id,
                'member_id' => Member::factory()->create()->id,
                'number_of_attendees' => 2,
            ]);

            return [
                new EventSubscriptionCreatedNotification($subscription),
                expectedTarget('activity', [
                    'activity' => $event->ulid,
                    'event_subscription' => $subscription->ulid,
                ]),
            ];
        }],
        FinancialReportReadyNotification::class => [function () {
            $report = FinancialReport::factory()->create();

            return [
                new FinancialReportReadyNotification($report),
                expectedTarget('financial_report', ['financial_report' => $report->ulid]),
            ];
        }],
        FinancialReportFailedNotification::class => [function () {
            $report = FinancialReport::factory()->create();

            return [
                new FinancialReportFailedNotification($report),
                expectedTarget('financial_report', ['financial_report' => $report->ulid]),
            ];
        }],
        LedgerEntryReceiptedNotification::class => [function () {
            $entry = LedgerEntry::factory()->create();

            return [
                new LedgerEntryReceiptedNotification($entry),
                expectedTarget('ledger_entry', ['ledger_entry' => $entry->ulid]),
            ];
        }],
        LedgerImportCompletedNotification::class => [function () {
            $import = LedgerImport::factory()->create();

            return [
                new LedgerImportCompletedNotification($import),
                expectedTarget('ledger_import', ['ledger_import' => $import->ulid]),
            ];
        }],
        MemberCredentialsIssuedNotification::class => [function () {
            $member = Member::factory()->create();

            return [
                new MemberCredentialsIssuedNotification($member, 'secret-password'),
                expectedTarget('member', ['member' => $member->ulid]),
            ];
        }],
        MemberSignInInvitedNotification::class => [function () {
            $member = Member::factory()->create();

            return [
                new MemberSignInInvitedNotification($member),
                expectedTarget('member', ['member' => $member->ulid]),
            ];
        }],
        MissionApprovedNotification::class => [fn() => missionCase(MissionApprovedNotification::class)],
        MissionCancelledNotification::class => [fn() => missionCase(MissionCancelledNotification::class)],
        MissionDayNudgeNotification::class => [fn() => missionCase(MissionDayNudgeNotification::class, 1, 1)],
        MissionFollowUpNotification::class => [
            fn() => missionCase(MissionFollowUpNotification::class, ['Debrief Notes']),
        ],
        MissionScheduleReminderNotification::class => [
            fn() => [new MissionScheduleReminderNotification(3), expectedTarget('missions', [])],
        ],
        MissionMorningDigestNotification::class => [
            fn() => [new MissionMorningDigestNotification(['one', 'two']), expectedTarget('missions', [])],
        ],
        MissionPostponedNotification::class => [fn() => missionCase(MissionPostponedNotification::class)],
        MissionServicedNotification::class => [fn() => missionCase(MissionServicedNotification::class)],
        MissionWhatsAppGroupLinkedNotification::class => [
            fn() => missionCase(MissionWhatsAppGroupLinkedNotification::class),
        ],
        MissionExecutiveSummariesReportNotification::class => [
            fn() => [
                new MissionExecutiveSummariesReportNotification('summaries.pdf', 3),
                expectedTarget('report', []),
            ],
        ],
        MissionGroundSuggestionReceivedNotification::class => [function () {
            $suggestion = MissionGroundSuggestion::factory()->create();

            return [
                new MissionGroundSuggestionReceivedNotification($suggestion),
                expectedTarget('mission_ground_suggestion', ['mission_ground_suggestion' => $suggestion->ulid]),
            ];
        }],
        MissionSubscriptionReceivedNotification::class => [
            fn() => subscriptionCase(MissionSubscriptionReceivedNotification::class),
        ],
        MissionSubscriptionStatusChangedNotification::class => [
            fn() => subscriptionCase(MissionSubscriptionStatusChangedNotification::class),
        ],
        MissionWrappedReadyNotification::class => [function () {
            $wrapped = MissionWrapped::factory()->completed()->create();

            return [
                new MissionWrappedReadyNotification($wrapped),
                expectedTarget('mission_wrapped', ['mission_wrapped' => $wrapped->ulid]),
            ];
        }],
        PledgeDueNotification::class => [function () {
            $pledge = Pledge::factory()->create();

            return [new PledgeDueNotification($pledge), expectedTarget('pledge', ['pledge' => $pledge->ulid])];
        }],
        PrayerRequestReceivedNotification::class => [function () {
            $request = PrayerRequest::factory()->create();

            return [
                new PrayerRequestReceivedNotification($request),
                expectedTarget('prayer_request', ['prayer_request' => $request->ulid]),
            ];
        }],
        PRFEventAnnouncedNotification::class => [function () {
            $event = PRFEvent::factory()->create();

            return [
                new PRFEventAnnouncedNotification($event),
                expectedTarget('activity', ['activity' => $event->ulid]),
            ];
        }],
        RequisitionApprovedNotification::class => [
            fn() => requisitionCase(RequisitionApprovedNotification::class, 'requisition.xlsx'),
        ],
        RequisitionRecalledNotification::class => [
            fn() => requisitionCase(RequisitionRecalledNotification::class),
        ],
        RequisitionRejectedNotification::class => [
            fn() => requisitionCase(RequisitionRejectedNotification::class),
        ],
        RequisitionReviewRequestedNotification::class => [
            fn() => requisitionCase(RequisitionReviewRequestedNotification::class),
        ],
        StudentEnquiryCreatedNotification::class => [function () {
            $enquiry = StudentEnquiry::factory()->create();

            return [
                new StudentEnquiryCreatedNotification($enquiry),
                expectedTarget('student_enquiry', ['student_enquiry' => $enquiry->ulid]),
            ];
        }],
        StudentEnquiryReplyCreatedNotification::class => [function () {
            $reply = StudentEnquiryReply::factory()->create();

            return [
                new StudentEnquiryReplyCreatedNotification($reply),
                expectedTarget('student_enquiry', ['student_enquiry' => $reply->studentEnquiry->ulid]),
            ];
        }],
        MissionSessionAddedNotification::class => [function () {
            $session = MissionSession::factory()->create();

            return [
                new MissionSessionAddedNotification($session),
                expectedTarget('mission_session', [
                    'mission_session' => $session->ulid,
                    'mission' => $session->mission->ulid,
                ]),
            ];
        }],
        SessionsFilledByAINotification::class => [fn() => missionCase(SessionsFilledByAINotification::class)],
        CourseworkMissingNotification::class => [
            fn() => subscriptionCase(CourseworkMissingNotification::class, ['Mission Policy']),
        ],
        SubscriptionExemptedNotification::class => [
            fn() => subscriptionCase(SubscriptionExemptedNotification::class),
        ],
        HeldApplicationClearedNotification::class => [
            fn() => subscriptionCase(HeldApplicationClearedNotification::class),
        ],
        RequisitionPaidOutNotification::class => [
            fn() => requisitionCase(RequisitionPaidOutNotification::class, '13 Dec 2026'),
        ],
        TenantProvisionedNotification::class => [
            fn() => [
                new TenantProvisionedNotification(tenant(), PRFMemberEmailMode::PERSONAL, 'secret-token'),
                expectedTarget('tenant', ['tenant' => (string) tenant()->id]),
            ],
        ],
    ];
}

it('stores every notification with a target', function (Closure $case) {
    [$notification, $target] = $case();
    $member = Member::factory()->create();
    $notification->id = (string) Str::uuid();

    app(DatabaseChannel::class)->send($member, $notification);

    $row = $member->notifications()->sole();
    $data = $row->data;

    expect($notification->via($member))
        ->toContain('database')
        ->and($row->getAttribute('tenant_id'))
        ->toBe(tenant()->getTenantKey())
        ->and($data['type'])
        ->toBe($notification->type()->value)
        ->and($data['title'])
        ->not->toBeEmpty()->and($data['body'])
        ->not->toBeEmpty()->and($data['target'])->toEqual($target)->and(json_encode($data))
        ->not->toContain('secret-');
})->with(storedNotificationCases());

it('push data carries the same target as the stored row', function (Closure $case) {
    [$notification, $target] = $case();
    $member = Member::factory()->create();

    $push = $notification->toFcm($member)->data;

    expect($push['target_kind'])
        ->toBe($target['kind'])
        ->and(json_decode($push['target'], true))
        ->toEqual($notification->toArray($member)['target'])
        ->and($push['type'])
        ->toBe($notification->type()->value)
        ->and(array_filter($push, fn($value) => !is_string($value)))
        ->toBeEmpty();
})->with(array_filter(
    storedNotificationCases(),
    fn(string $class) => method_exists($class, 'toFcm'),
    ARRAY_FILTER_USE_KEY,
));

it('covers every notification class', function () {
    $classes = collect(File::allFiles(app_path('Notifications')))
        ->map(
            fn($file) => 'App\\Notifications\\' . str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname()),
        )
        ->filter(
            fn(string $class) => str_ends_with($class, 'Notification') && !str_ends_with($class, 'BaseNotification'),
        );

    expect(array_keys(storedNotificationCases()))->toEqualCanonicalizing($classes->values()->all());

    $classes->each(fn(string $class) => expect(class_uses_recursive($class))->toContain(StoresWithTarget::class));
});

it('never stores for a notifiable that is not a model', function (Closure $case) {
    [$notification] = $case();
    $adHoc = new class {
        public function getKey(): string
        {
            return 'mission-desk';
        }
    };

    expect($notification->via(Notification::route('mail', 'desk@example.org')))
        ->not->toContain('database')->and($notification->via($adHoc))
        ->not->toContain('database');
})->with(storedNotificationCases());

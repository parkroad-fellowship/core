<?php

use App\Enums\PRFActiveStatus;
use App\Enums\PRFMorphType;
use App\Enums\PRFProcessingStatus;
use App\Enums\PRFReportSummaryKind;
use App\Filament\Resources\PRFEvents\Pages\ViewPRFEvent;
use App\Jobs\ReportSummary\GenerateJob;
use App\Models\EventSpeaker;
use App\Models\EventSubscription;
use App\Models\Member;
use App\Models\PRFEvent;
use App\Models\ReportSummary;
use App\Models\Speaker;
use App\Models\Transcript;
use App\Services\AI\Context\EventSummaryContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function eventEnding(string $date): PRFEvent
{
    return PRFEvent::factory()->create([
        'start_date' => $date,
        'end_date' => $date,
        'status' => PRFActiveStatus::ACTIVE,
    ]);
}

beforeEach(function () {
    $this->travelTo('2026-12-10 06:00:00 UTC');
    Queue::fake();
});

it('summarizes events that ended yesterday', function () {
    $yesterday = eventEnding('2026-12-09');
    eventEnding('2026-12-10');
    eventEnding('2026-12-08');
    $tenant = tenant();
    tenancy()->end();

    $this->artisan('prf:events:summarize-ended')->assertSuccessful();

    initTenancy($tenant);
    $summary = ReportSummary::query()->sole();
    expect($summary->summarizable_id)
        ->toBe($yesterday->id)
        ->and($summary->kind)
        ->toBe(PRFReportSummaryKind::EVENT_REPORT);
    Queue::assertPushed(GenerateJob::class, 1);
});

it('skips events that already have a report', function () {
    $reported = eventEnding('2026-12-09');
    ReportSummary::factory()->create([
        'summarizable_type' => PRFMorphType::EVENT->value,
        'summarizable_id' => $reported->id,
        'kind' => PRFReportSummaryKind::EVENT_REPORT,
        'status' => PRFProcessingStatus::COMPLETED,
    ]);
    eventEnding('2026-12-09');
    $tenant = tenant();
    tenancy()->end();

    $this->artisan('prf:events:summarize-ended')->assertSuccessful();

    initTenancy($tenant);
    Queue::assertPushed(GenerateJob::class, 1);
});

it('gathers registrations and speakers, and does not invent attendance', function () {
    // Creating a member onboards them, which needs the tenant's roles.
    new RolesAndPermissionsSeeder()->run();
    $event = eventEnding('2026-12-09');
    EventSubscription::factory()->create([
        'prf_event_id' => $event->id,
        'member_id' => Member::factory()->create()->id,
        'number_of_attendees' => 3,
    ]);
    EventSpeaker::create([
        'prf_event_id' => $event->id,
        'speaker_id' => Speaker::factory()->create(['name' => 'Pastor Otieno'])->id,
        'topic' => 'Purity',
    ]);

    $context = EventSummaryContext::for($event);

    expect($context['attendance'])
        ->toBe(['registrations' => 1, 'expected_attendees' => 3, 'attended' => null])
        ->and($context['speakers'])
        ->toBe([['name' => 'Pastor Otieno', 'topic' => 'Purity']])
        ->and($context['recordings'])
        ->toBe([]);
});

it('queues an event report from the event page', function () {
    Filament::setCurrentPanel('admin');
    test()->actingAs(tenantUser(createOrGetTenant(), ['super admin']));
    $event = eventEnding('2026-12-09');

    Livewire::test(ViewPRFEvent::class, ['record' => $event->ulid])->callAction('generate_report');

    expect(ReportSummary::query()->sole()->requested_by)->not->toBeNull();
    Queue::assertPushed(GenerateJob::class, 1);
});

it("gives the event report its recordings' summaries", function () {
    new RolesAndPermissionsSeeder()->run();
    Storage::fake(config()->string('media-library.disk_name'));
    $event = eventEnding('2026-12-09');
    $transcript = Transcript::factory()->forEvent($event)->succeeded()->create();
    Transcript::factory()->forEvent($event)->create();
    ReportSummary::factory()->create([
        'summarizable_type' => PRFMorphType::TRANSCRIPT->value,
        'summarizable_id' => $transcript->id,
        'kind' => PRFReportSummaryKind::TRANSCRIPT,
        'status' => PRFProcessingStatus::COMPLETED,
        'content' => 'They taught on purity.',
    ]);

    $context = EventSummaryContext::for($event);

    expect($context['recordings'])->toBe([[
        'title' => $transcript->media?->name,
        'summary' => 'They taught on purity.',
    ]]);
});

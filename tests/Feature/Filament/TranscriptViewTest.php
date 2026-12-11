<?php

use App\Enums\PRFTranscriptionStatus;
use App\Filament\Resources\Missions\Pages\ViewMission;
use App\Filament\Resources\Missions\RelationManagers\MissionSessionsRelationManager;
use App\Filament\Resources\PRFEvents\Pages\ViewPRFEvent;
use App\Models\Mission;
use App\Models\MissionSession;
use App\Models\Transcript;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake(config()->string('media-library.disk_name'));
    Filament::setCurrentPanel('admin');
    $user = tenantUser(createOrGetTenant(), ['super admin', 'member']);
    // The sessions table renders times in the viewer's timezone.
    $user->timezone = 'Africa/Nairobi';
    test()->actingAs($user);
});

it("shows each transcript's status and share link", function () {
    $mission = Mission::factory()->create();
    $session = MissionSession::factory()->create(['mission_id' => $mission->id]);
    $succeeded = Transcript::factory()->forMissionSession($session)->succeeded()->create();
    $text = $session
        ->addMediaFromString('Speaker 1: Good morning.')
        ->usingFileName("{$succeeded->ulid}.txt")
        ->toMediaCollection(Transcript::TRANSCRIPT_TEXT);
    $succeeded->update(['text_media_id' => $text->id]);
    Transcript::factory()
        ->forMissionSession($session)
        ->create([
            'status' => PRFTranscriptionStatus::FAILED,
            'error' => 'Azure could not read the audio.',
        ]);

    Livewire::test(MissionSessionsRelationManager::class, [
        'ownerRecord' => $mission,
        'pageClass' => ViewMission::class,
    ])
        ->mountAction(TestAction::make('view')->table($session))
        ->assertMountedActionModalSee('Succeeded')
        ->assertMountedActionModalSee('Copy share link')
        ->assertMountedActionModalSee('Speaker 1: Good morning.')
        ->assertMountedActionModalSee('Azure could not read the audio.');
});

it('shows the transcripts of an event on its page', function () {
    $transcript = Transcript::factory()->forEvent()->succeeded()->create();

    Livewire::test(ViewPRFEvent::class, ['record' => $transcript->transcriptable->ulid])
        ->assertOk()
        ->assertSee('Speaker 1: Good morning.');
});

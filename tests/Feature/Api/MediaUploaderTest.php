<?php

use App\Models\Mission;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public', 'media-library.queue_conversions_by_default' => false]);
});

it('says who uploaded a mission photo', function () {
    $mission = Mission::factory()->create();
    $request = actingAsTenantUser();
    $user = auth()->user();

    $request
        ->post(
            route('api.missions.attach-media', $mission->ulid),
            [
                'media_file' => UploadedFile::fake()->image('photo.jpg'),
                'collection' => Mission::MISSION_PHOTOS,
            ],
            ['Accept' => 'application/json'],
        )
        ->assertSuccessful()
        ->assertJsonPath('data.uploaded_by_user_ulid', $user->ulid);

    $request
        ->getJson(route('api.missions.get-media', [$mission->ulid, 'collections' => Mission::MISSION_PHOTOS]))
        ->assertOk()
        ->assertJsonPath('data.0.uploaded_by_user_ulid', $user->ulid);
});

it('gives null for media without an uploader', function () {
    $mission = Mission::factory()->create();
    $mission->addMedia(UploadedFile::fake()->image('photo.jpg'))->toMediaCollection(Mission::MISSION_PHOTOS);

    actingAsTenantUser()
        ->getJson(route('api.missions.get-media', [$mission->ulid, 'collections' => Mission::MISSION_PHOTOS]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.uploaded_by_user_ulid', null);
});

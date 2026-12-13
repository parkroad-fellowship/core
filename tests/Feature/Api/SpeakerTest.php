<?php

use App\Jobs\Media\DeleteTemporaryFileJob;
use App\Models\Speaker;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('azure_tmp');
    config(['media-library.disk_name' => 'public', 'media-library.queue_conversions_by_default' => false]);
    Queue::fake([DeleteTemporaryFileJob::class]);
    // The client uploads to temporary storage first; the API downloads the file from there.
    $photo = UploadedFile::fake()->image('photo.jpg', 800, 600)->getContent();
    // A fresh response per request: a shared response body is already read by the second download.
    Http::fake(['*' => fn() => Http::response($photo)]);
});

/**
 * Attach a photo through the API and return the response.
 */
function addSpeakerPhoto(Speaker $speaker, string $name)
{
    return actingAsTenantUser()->postJson(route('api.speakers.photos.store', $speaker->ulid), [
        'media_file_storage_path' => "tmp/{$name}",
    ])->assertSuccessful();
}

it('searches by name, phone or email', function () {
    Speaker::factory()->create(['name' => 'Grace Wanjiru', 'phone_number' => '0700000001', 'email' => 'g@one.test']);
    Speaker::factory()->create(['name' => 'Peter Otieno', 'phone_number' => '0711222333', 'email' => 'p@two.test']);
    Speaker::factory()->create([
        'name' => 'Mary Achieng',
        'phone_number' => '0700000003',
        'email' => 'mary@three.test',
    ]);

    foreach ([
        'wanjiru' => 'Grace Wanjiru',
        '222333' => 'Peter Otieno',
        'mary@three' => 'Mary Achieng',
    ] as $term => $name) {
        actingAsTenantUser()
            ->getJson(route('api.speakers.index', ['filter' => ['search' => (string) $term]]))
            ->assertSuccessful()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', $name);
    }
});

it('sorts by name', function () {
    foreach (['Brian', 'Caleb', 'Abel'] as $name) {
        Speaker::factory()->create(['name' => $name]);
    }

    actingAsTenantUser()
        ->getJson(route('api.speakers.index', ['sort' => 'name']))
        ->assertSuccessful()
        ->assertJsonPath('data.0.name', 'Abel')
        ->assertJsonPath('data.1.name', 'Brian')
        ->assertJsonPath('data.2.name', 'Caleb');
});

it('adds a photo and makes the first one the main photo', function () {
    $speaker = Speaker::factory()->create();

    $first = addSpeakerPhoto($speaker, 'first.jpg')->json('data.main_photo.id');
    $response = addSpeakerPhoto($speaker, 'second.jpg');

    $response->assertJsonPath('data.main_photo.id', $first);

    actingAsTenantUser()
        ->getJson(route('api.speakers.show', [$speaker->ulid, 'include' => 'photos']))
        ->assertSuccessful()
        ->assertJsonCount(2, 'data.photos')
        ->assertJsonPath('data.main_photo.id', $first)
        ->assertJsonStructure(['data' => ['main_photo' => ['id', 'thumb_url', 'original_url']]]);

    expect($speaker->photos()->first()->hasGeneratedConversion(Speaker::THUMB_CONVERSION))->toBeTrue();
});

it('changes the main photo', function () {
    $speaker = Speaker::factory()->create();
    addSpeakerPhoto($speaker, 'first.jpg');
    addSpeakerPhoto($speaker, 'second.jpg');
    $second = $speaker->photos()->get()->last()->uuid;

    actingAsTenantUser()
        ->postJson(route('api.speakers.photos.main', [$speaker->ulid, $second]))
        ->assertSuccessful()
        ->assertJsonPath('data.main_photo.id', $second);

    expect($speaker
        ->photos()
        ->get()
        ->filter(fn($photo) => $photo->getCustomProperty(Speaker::MAIN_PHOTO_PROPERTY)))->toHaveCount(1);
});

it('deleting the main photo promotes the next', function () {
    $speaker = Speaker::factory()->create();
    addSpeakerPhoto($speaker, 'first.jpg');
    addSpeakerPhoto($speaker, 'second.jpg');
    [$first, $second] = $speaker->photos()->pluck('uuid')->all();

    actingAsTenantUser()->deleteJson(route('api.speakers.photos.destroy', [$speaker->ulid, $first]))->assertNoContent();

    actingAsTenantUser()
        ->getJson(route('api.speakers.show', $speaker->ulid))
        ->assertJsonPath('data.main_photo.id', $second);

    expect($speaker->photos()->first()->getCustomProperty(Speaker::MAIN_PHOTO_PROPERTY))->toBeTrue();
});

it('never touches the photo of another speaker', function () {
    $speaker = Speaker::factory()->create();
    $other = Speaker::factory()->create();
    addSpeakerPhoto($other, 'first.jpg');
    $uuid = $other->photos()->first()->uuid;

    actingAsTenantUser()->postJson(route('api.speakers.photos.main', [$speaker->ulid, $uuid]))->assertNotFound();
    actingAsTenantUser()->deleteJson(route('api.speakers.photos.destroy', [$speaker->ulid, $uuid]))->assertNotFound();

    expect($other->photos()->count())->toBe(1);
});

it('validates the photo payload', function () {
    $speaker = Speaker::factory()->create();

    actingAsTenantUser()
        ->postJson(route('api.speakers.photos.store', $speaker->ulid), [])
        ->assertJsonValidationErrors('media_file_storage_path');

    actingAsTenantUser()->postJson(route('api.speakers.photos.store', $speaker->ulid), [
        'media_file_storage_path' => 'tmp/a.heic',
    ])->assertJsonValidationErrors('media_file_storage_path');
});

it('forbids changing photos without edit rights', function () {
    $speaker = Speaker::factory()->create();

    actingAsTenantUser(['member'])->postJson(route('api.speakers.photos.store', $speaker->ulid), [
        'media_file_storage_path' => 'tmp/a.jpg',
    ])->assertForbidden();
});

it('creates a speaker without a phone number', function () {
    actingAsTenantUser()->postJson(route('api.speakers.store'), [
        'name' => 'No Phone',
    ])->assertSuccessful()->assertJsonPath('data.phone_number', null)->assertJsonPath('data.created_by_ai', false)->assertJsonPath('data.main_photo', null);

    $this->assertDatabaseHas('speakers', ['name' => 'No Phone', 'phone_number' => null]);
});

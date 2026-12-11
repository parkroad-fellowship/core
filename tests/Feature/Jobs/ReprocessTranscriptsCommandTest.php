<?php

use App\Events\Transcript\TranscriptSucceeded;
use App\Jobs\Transcript\ReformatTranscriptJob;
use App\Jobs\Transcript\SubmitTranscriptionJob;
use App\Models\Transcript;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    new RolesAndPermissionsSeeder()->run();
    // Tenancy rebuilds the local disks for each tenant, which would drop a fake of those.
    config(['media-library.disk_name' => 'azure']);
    Storage::fake('azure');
    Queue::fake();
});

/**
 * Runs the command the way the scheduler would: with no tenant initialised.
 *
 * @param  array<string, mixed>  $options
 */
function reprocess(array $options = []): string
{
    $tenant = tenant();
    tenancy()->end();

    expect(Artisan::call('prf:transcripts:reprocess', $options))->toBe(0);
    $output = Artisan::output();

    initTenancy($tenant);

    return $output;
}

it('requeues old-format transcripts in place', function () {
    $old = Transcript::factory()->count(2)->create();
    Transcript::factory()->create(['submitted_at' => now()]);

    reprocess();

    Queue::assertPushed(SubmitTranscriptionJob::class, 2);
    Queue::assertPushed(SubmitTranscriptionJob::class, fn(SubmitTranscriptionJob $job) => $old->pluck(
        'ulid',
    )->contains($job->transcript->ulid));
    expect(Transcript::query()->count())->toBe(3);
});

it('includes already converted transcripts when asked', function (Closure $options) {
    $transcript = Transcript::factory()->create(['submitted_at' => now()]);

    reprocess($options($transcript));

    Queue::assertPushed(SubmitTranscriptionJob::class, 1);
})->with([
    'all' => [fn(Transcript $transcript): array => ['--all' => true]],
    'by ulid' => [fn(Transcript $transcript): array => ['--transcript' => [$transcript->ulid]]],
]);

it('skips transcripts whose audio is gone', function () {
    $transcript = Transcript::factory()->create();
    Storage::disk('azure')->delete($transcript->media->getPathRelativeToRoot());

    expect(reprocess())->toContain('1 skipped');
    Queue::assertNotPushed(SubmitTranscriptionJob::class);
});

it('changes nothing on a dry run', function () {
    Transcript::factory()->create();

    expect(reprocess(['--dry-run' => true]))->toContain('1 to queue');
    Queue::assertNotPushed(SubmitTranscriptionJob::class);
});

/** A transcript whose text was stored as one block, with the phrases it came from. */
function unbrokenTranscript(): Transcript
{
    $first = str_repeat('a', 249) . '.';
    $second = str_repeat('b', 249) . '.';

    return Transcript::factory()
        ->succeeded()
        ->create([
            'transcription_content' => "Speaker 1: {$first} {$second}",
            'phrases' => [
                ['speaker' => 1, 'offset' => 0, 'duration' => 5, 'locale' => 'en-KE', 'text' => $first],
                ['speaker' => 1, 'offset' => 8, 'duration' => 5, 'locale' => 'en-KE', 'text' => $second],
            ],
        ]);
}

it('queues reformatting from the stored phrases without transcribing again', function () {
    unbrokenTranscript();
    Transcript::factory()->create();

    expect(reprocess(['--reformat' => true]))->toContain('1 queued for reformatting');

    Queue::assertPushed(ReformatTranscriptJob::class, 1);
    Queue::assertNotPushed(SubmitTranscriptionJob::class);
});

it('rewrites the text and its file in paragraphs', function () {
    Event::fake([TranscriptSucceeded::class]);
    Http::preventStrayRequests();
    $transcript = unbrokenTranscript();

    app()->call([new ReformatTranscriptJob($transcript), 'handle']);
    app()->call([new ReformatTranscriptJob($transcript->fresh()), 'handle']);

    $transcript->refresh();
    expect($transcript->transcription_content)
        ->toContain(".\n\nbbb")
        ->and($transcript->textFile?->file_name)
        ->toBe("{$transcript->ulid}.txt")
        ->and(Storage::disk('azure')->get($transcript->textFile->getPathRelativeToRoot()))
        ->toBe($transcript->transcription_content)
        ->and($transcript->transcriptable?->getMedia(Transcript::TRANSCRIPT_TEXT))
        ->toHaveCount(1);
    // Same words, so there is nothing new to summarize.
    Event::assertNotDispatched(TranscriptSucceeded::class);
});

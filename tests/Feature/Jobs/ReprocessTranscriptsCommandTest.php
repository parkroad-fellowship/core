<?php

use App\Jobs\Transcript\SubmitTranscriptionJob;
use App\Models\Transcript;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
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

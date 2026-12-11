<?php

use App\Exceptions\AIUnavailableException;
use App\Jobs\Middleware\SkipWhenIntegrationMissing;

it('releases a job until the 1st when AI is paused', function (string $now, string $resumesAt) {
    $this->travelTo($now);
    $job = new class {
        public ?int $releasedFor = null;

        public function release(int $delay): void
        {
            $this->releasedFor = $delay;
        }
    };

    new SkipWhenIntegrationMissing()->handle($job, fn() => throw new AIUnavailableException());

    expect($job->releasedFor)->toBe((int) now()->diffInSeconds($resumesAt, absolute: true));
})->with([
    'mid month' => ['2026-12-10 16:00:00 UTC', '2027-01-01 00:10:00 UTC'],
    'just before the budget resets' => ['2027-01-01 00:05:00 UTC', '2027-01-01 00:10:00 UTC'],
    'while Foundry is still being switched back on' => ['2027-01-01 00:10:30 UTC', '2027-01-01 00:25:30 UTC'],
]);

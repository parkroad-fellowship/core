<?php

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessing;

function queuedJob(?string $tenantID): Job
{
    $job = Mockery::mock(Job::class)->shouldIgnoreMissing();
    $job->shouldReceive('payload')->andReturn($tenantID === null ? [] : ['tenant_id' => $tenantID]);

    return $job;
}

it('leaves the tenant after a job that throws and will be retried', function () {
    $tenantID = createOrGetTenant()->id;
    tenancy()->end();
    $job = queuedJob($tenantID);

    // What the worker fires for such a job: no JobProcessed and no JobFailed.
    event(new JobProcessing('database', $job));
    expect(tenant('id'))->toBe($tenantID);
    event(new JobExceptionOccurred('database', $job, new RuntimeException('Try again.')));
    event(new JobAttempted('database', $job));

    expect(tenancy()->initialized)->toBeFalse();
});

it('keeps the tenant for a job run inside another, and leaves it after the outer one', function () {
    $tenantID = createOrGetTenant()->id;
    tenancy()->end();
    $outer = queuedJob($tenantID);
    $inner = queuedJob($tenantID);

    event(new JobProcessing('database', $outer));
    event(new JobProcessing('sync', $inner));
    event(new JobAttempted('sync', $inner));
    expect(tenant('id'))->toBe($tenantID);
    event(new JobAttempted('database', $outer));

    expect(tenancy()->initialized)->toBeFalse();
});

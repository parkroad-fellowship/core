<?php

namespace App\Tenancy;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobRetryRequested;
use Stancl\Tenancy\Bootstrappers\QueueTenancyBootstrapper as BaseQueueTenancyBootstrapper;

/**
 * Leaves each job's tenant when the job is over, however it ended. The package's listener waits
 * for `JobProcessed` or `JobFailed`, neither of which fires for a job that throws and will be
 * retried, and keeps one "previous tenant", which a job run inside another overwrites. Either way
 * the worker stayed in the tenant and ran its next job there.
 */
class QueueTenancyBootstrapper extends BaseQueueTenancyBootstrapper
{
    protected static function setUpJobListener(Dispatcher $dispatcher): void
    {
        // One entry per job being run, the innermost last.
        $previousTenants = [];

        $dispatcher->listen(JobProcessing::class, function (JobProcessing $event) use (&$previousTenants) {
            $previousTenants[] = tenant();

            static::initializeTenancyForQueue($event->job->payload()['tenant_id'] ?? null);
        });

        $dispatcher->listen(JobRetryRequested::class, function (JobRetryRequested $event) {
            static::initializeTenancyForQueue($event->payload()['tenant_id'] ?? null);
        });

        // Fired last for every job, after its failure handling and release.
        $dispatcher->listen(JobAttempted::class, function () use (&$previousTenants) {
            if ($previousTenants === []) {
                return;
            }

            $previous = array_pop($previousTenants);

            if ($previous === null) {
                tenancy()->end();

                return;
            }

            tenancy()->initialize($previous);
        });
    }
}

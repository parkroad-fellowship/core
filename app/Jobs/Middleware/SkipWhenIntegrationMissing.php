<?php

namespace App\Jobs\Middleware;

use App\Exceptions\AIUnavailableException;
use App\Exceptions\IntegrationNotConfiguredException;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Fail closed without retrying: when the tenant has not configured an integration the job
 * needs, log it once and drop the job instead of burning retries. When AI is paused by the
 * monthly budget, hold the job until the budget resets.
 */
class SkipWhenIntegrationMissing
{
    public function handle(object $job, Closure $next): mixed
    {
        try {
            return $next($job);
        } catch (IntegrationNotConfiguredException $exception) {
            Log::warning('Job skipped: integration not configured', [
                'job' => $job::class,
                ...$exception->context(),
            ]);

            if (method_exists($job, 'delete')) {
                $job->delete();
            }

            return null;
        } catch (AIUnavailableException $exception) {
            $resumesAt = $exception->pausedUntil();

            Log::info('Job released: AI is paused', [
                'job' => $job::class,
                'resumes_at' => $resumesAt->toIso8601String(),
            ]);

            if (method_exists($job, 'release')) {
                $job->release((int) now()->diffInSeconds($resumesAt, absolute: true));
            }

            return null;
        }
    }
}

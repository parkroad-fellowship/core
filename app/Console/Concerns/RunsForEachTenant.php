<?php

namespace App\Console\Concerns;

use App\Models\Tenant;
use Throwable;

/**
 * Scheduled commands run without a tenant. Anything touching tenant data must run inside
 * each tenant so the tenant scope, RLS and that tenant's integration keys apply.
 *
 * One tenant failing (to boot or in the callback) is reported and the loop moves on to the
 * next tenant; the command then exits non-zero through tenantExitCode().
 */
trait RunsForEachTenant
{
    /**
     * Ids of the tenants that failed during the last forEachTenant() run.
     *
     * @var list<string>
     */
    protected array $failedTenants = [];

    /**
     * @param  callable(Tenant): void  $callback
     */
    protected function forEachTenant(callable $callback, bool $activeOnly = true): void
    {
        $this->failedTenants = [];

        Tenant::query()
            ->lazyById()
            ->filter(fn(Tenant $tenant): bool => !$activeOnly || $tenant->getAttribute('is_active') !== false)
            ->each(function (Tenant $tenant) use ($callback): void {
                try {
                    tenancy()->initialize($tenant);

                    $callback($tenant);
                } catch (Throwable $exception) {
                    report($exception);

                    $this->error("Tenant {$tenant->id}: {$exception->getMessage()}");
                    $this->failedTenants[] = (string) $tenant->id;
                } finally {
                    tenancy()->end();
                }
            });
    }

    /**
     * FAILURE when any tenant failed in the last forEachTenant() run, SUCCESS otherwise.
     */
    protected function tenantExitCode(): int
    {
        return $this->failedTenants === [] ? self::SUCCESS : self::FAILURE;
    }
}

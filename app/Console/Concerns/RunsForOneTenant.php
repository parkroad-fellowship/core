<?php

namespace App\Console\Concerns;

use App\Models\Tenant;

/**
 * For commands run by hand that act on one organisation's records. The command declares
 * `{--tenant= : The id of the tenant to run for}`.
 */
trait RunsForOneTenant
{
    /**
     * @param  callable(): int  $callback
     */
    protected function forTenantOption(callable $callback): int
    {
        $tenant = Tenant::query()->find($this->option('tenant'));

        if (!$tenant instanceof Tenant) {
            $this->error('Pass --tenant with the id of an existing tenant.');

            return self::FAILURE;
        }

        return (int) $tenant->run(fn(): int => $callback());
    }
}

<?php

namespace App\Services\Pledge;

use App\Models\Tenant;
use Illuminate\Support\Str;

/**
 * Which organisation a public, signed-out pledge belongs to. It never guesses between organisations.
 */
final class PledgeTenantResolver
{
    public function resolve(?string $requested = null): ?Tenant
    {
        // `is_active` lives in the tenant's JSON data, not in a column, so it is read from the model.
        $active = Tenant::query()
            ->with('domains')
            ->get()
            ->filter(fn(Tenant $tenant): bool => $tenant->getAttribute('is_active') !== false);

        if (filled($requested)) {
            return Str::isUlid($requested) ? $active->firstWhere('id', $requested) : null;
        }

        $domains = config()->array('prf.app.giving.pledge_tenant_domains');

        $configured = $active->first(
            fn(Tenant $tenant): bool => $tenant->domains->pluck('domain')->intersect($domains)->isNotEmpty(),
        );

        // A single organisation needs no domain to be told apart.
        return $configured ?? ($active->count() === 1 ? $active->first() : null);
    }
}

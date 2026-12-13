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
        $active = Tenant::query()->where('is_active', true);

        if (filled($requested)) {
            return Str::isUlid($requested) ? $active->whereKey($requested)->first() : null;
        }

        $configured = (clone $active)
            ->whereHas('domains', fn($query) => $query->whereIn(
                'domain',
                config()->array('prf.app.giving.pledge_tenant_domains'),
            ))
            ->first();

        if ($configured !== null) {
            return $configured;
        }

        // A single organisation needs no domain to be told apart.
        return (clone $active)->count() === 1 ? $active->first() : null;
    }
}

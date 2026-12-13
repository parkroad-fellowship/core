<?php

namespace App\Http\Middleware;

use App\Services\Pledge\PledgeTenantResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Stancl\Tenancy\Resolvers\RequestDataTenantResolver;

/**
 * Initializes tenancy for the public pledge endpoint so that a pledge gets a
 * tenant_id and shows up in the correct Treasurer panel. Central-domain
 * requests (the public pledge page) otherwise pass through without tenancy, so
 * this middleware takes the X-Tenant header, or the configured PRF tenant.
 */
class ResolvePledgeTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        if (tenancy()->initialized) {
            return $next($request);
        }

        $tenant = app(PledgeTenantResolver::class)->resolve($request->headers->get(
            RequestDataTenantResolver::headerName() ?? 'X-Tenant',
        ));

        abort_if(!$tenant, 422, 'This pledge could not be matched to an organisation.');

        tenancy()->initialize($tenant);

        try {
            return $next($request);
        } finally {
            tenancy()->end();
        }
    }
}

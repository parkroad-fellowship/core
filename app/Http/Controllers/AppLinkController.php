<?php

namespace App\Http\Controllers;

use App\Helpers\AppLink;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where an app link lands when the phone did not hand it to the app, and the two files that let a
 * phone do so. Not an App\Http\Controllers\Controller: that base is the API CRUD contract.
 */
final class AppLinkController
{
    /**
     * The target in the path is for the app; the page only offers the stores.
     */
    public function show(string $app, ?string $tenant = null): Response
    {
        abort_unless(in_array($app, AppLink::APPS, true), 404);

        return response()
            ->view('app-links.open', ['stores' => $this->storeURLs($app, $tenant)])
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function assetLinks(): JsonResponse
    {
        $statements = [];

        foreach (AppLink::APPS as $app) {
            $fingerprints = config("prf.app_links.apps.{$app}.android_sha256");

            if (blank($fingerprints)) {
                continue;
            }

            $statements[] = [
                'relation' => ['delegate_permission/common.handle_all_urls'],
                'target' => [
                    'namespace' => 'android_app',
                    'package_name' => config("prf.app_links.apps.{$app}.android_package"),
                    'sha256_cert_fingerprints' => $fingerprints,
                ],
            ];
        }

        return $this->wellKnown($statements);
    }

    public function appleAssociation(): JsonResponse
    {
        $team = config('prf.app_links.ios_team_id');
        $details = [];

        foreach (filled($team) ? AppLink::APPS : [] as $app) {
            $bundle = config("prf.app_links.apps.{$app}.ios_bundle_id");

            if (filled($bundle)) {
                $details[] = ['appIDs' => ["{$team}.{$bundle}"], 'components' => [['/' => "/open/{$app}/*"]]];
            }
        }

        return $this->wellKnown(['applinks' => ['details' => $details]]);
    }

    /**
     * The owner's configured URLs, else the ones in the tenant's App Settings.
     *
     * @return array<string, string>
     */
    private function storeURLs(string $app, ?string $tenant): array
    {
        $key = $app === 'missions' ? 'prf.app.app_stores' : 'prf.app.leadership_app';
        $model = Str::isUlid((string) $tenant) ? Tenant::query()->find($tenant) : null;

        $tenantURLs = $model?->run(fn(): array => [
            'android' => config("{$key}.android.url"),
            'ios' => config("{$key}.ios.url"),
            'huawei' => config("{$key}.huawei.url"),
        ]) ?? [];

        $configured = array_filter((array) config("prf.app_links.apps.{$app}.store_urls"));

        // Tenants type these, so anything but https (javascript:, data:) never becomes a link.
        return array_filter(
            [...$tenantURLs, ...$configured],
            static fn(mixed $url): bool => (
                is_string($url)
                && str_starts_with($url, 'https://')
                && filter_var($url, FILTER_VALIDATE_URL) !== false
            ),
        );
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private function wellKnown(array $body): JsonResponse
    {
        return response()->json($body, 200, ['Cache-Control' => 'public, max-age=3600'], JSON_UNESCAPED_SLASHES);
    }
}

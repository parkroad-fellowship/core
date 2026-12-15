<?php

namespace App\Helpers;

use LogicException;

/**
 * The link that opens a target in an app: `<api>/open/{app}/{tenant}/{kind}/{ulid}`, where ulid is
 * the one named after the kind and the others follow as query parameters. A phone without the app
 * gets the fallback page with the store links.
 */
final class AppLink
{
    public const APPS = ['leadership', 'missions'];

    /**
     * @param  array{kind: string, ulids: array<string, string>}  $target
     */
    public static function for(string $app, array $target): string
    {
        // Without a tenant the path cannot be parsed, so no link is better than a broken one.
        $tenant = tenant()?->getTenantKey() ?? throw new LogicException('An app link needs a tenant.');

        $url = rtrim((string) config('app.url'), '/') . "/open/{$app}/{$tenant}/{$target['kind']}";
        $ulids = $target['ulids'];

        if (isset($ulids[$target['kind']])) {
            $url .= '/' . $ulids[$target['kind']];
            unset($ulids[$target['kind']]);
        }

        return $ulids === [] ? $url : $url . '?' . http_build_query($ulids);
    }

    /**
     * Tenants type their store URLs, so anything but https (javascript:, data:) never becomes a link.
     *
     * @param  array<string, mixed>  $urls
     * @return array<string, string>
     */
    public static function httpsOnly(array $urls): array
    {
        return array_filter(
            $urls,
            static fn(mixed $url): bool => (
                is_string($url)
                && str_starts_with($url, 'https://')
                && filter_var($url, FILTER_VALIDATE_URL) !== false
            ),
        );
    }
}

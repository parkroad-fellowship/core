<?php

namespace App\Helpers;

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
        $url = rtrim((string) config('app.url'), '/') . "/open/{$app}";
        $ulids = $target['ulids'];
        $tenant = tenant()?->getTenantKey();

        if ($tenant !== null) {
            $url .= "/{$tenant}/{$target['kind']}";

            if (isset($ulids[$target['kind']])) {
                $url .= '/' . $ulids[$target['kind']];
                unset($ulids[$target['kind']]);
            }
        }

        return $ulids === [] ? $url : $url . '?' . http_build_query($ulids);
    }
}

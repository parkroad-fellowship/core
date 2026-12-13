<?php

/*
 | What lets a phone open `<api>/open/{app}/…` in the app, and where to send a phone without it.
 | The package and bundle ids are the apps' production ids. The team id, certificate fingerprints
 | and store URLs are supplied by the owner; an app with none is left out of the association file.
 | An empty store URL falls back to the tenant's App Settings.
 */

$list = static fn(string $key): array => array_values(array_filter(array_map('trim', explode(
    ',',
    (string) env($key, ''),
))));

return [
    'ios_team_id' => env('APP_LINKS_IOS_TEAM_ID'),
    'apps' => [
        'leadership' => [
            'android_package' => env('APP_LINKS_LEADERSHIP_ANDROID_PACKAGE', 'org.parkroadfellowship.leadership'),
            'android_sha256' => $list('APP_LINKS_LEADERSHIP_ANDROID_SHA256'),
            'ios_bundle_id' => env('APP_LINKS_LEADERSHIP_IOS_BUNDLE_ID', 'leadership.parkroadfellowship.org'),
            'store_urls' => [
                'android' => env('APP_LINKS_LEADERSHIP_ANDROID_URL'),
                'ios' => env('APP_LINKS_LEADERSHIP_IOS_URL'),
                'huawei' => env('APP_LINKS_LEADERSHIP_HUAWEI_URL'),
            ],
        ],
        'missions' => [
            'android_package' => env('APP_LINKS_MISSIONS_ANDROID_PACKAGE', 'org.parkroadfellowship.app'),
            'android_sha256' => $list('APP_LINKS_MISSIONS_ANDROID_SHA256'),
            'ios_bundle_id' => env('APP_LINKS_MISSIONS_IOS_BUNDLE_ID', 'app.parkroadfellowship.org'),
            'store_urls' => [
                'android' => env('APP_LINKS_MISSIONS_ANDROID_URL'),
                'ios' => env('APP_LINKS_MISSIONS_IOS_URL'),
                'huawei' => env('APP_LINKS_MISSIONS_HUAWEI_URL'),
            ],
        ],
    ],
];

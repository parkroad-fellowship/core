<?php

use App\Helpers\AppLink;
use App\Models\Member;
use App\Models\Mission;
use App\Models\StudentEnquiryReply;
use App\Notifications\Mission\MissionApprovedNotification;
use App\Notifications\StudentEnquiryReply\StudentEnquiryReplyCreatedNotification;

it('serves both association files as JSON', function () {
    config([
        'prf.app_links.ios_team_id' => 'TEAMID',
        'prf.app_links.apps.leadership.android_sha256' => ['AA:BB'],
        'prf.app_links.apps.missions.android_sha256' => [],
    ]);

    $this
        ->get('/.well-known/assetlinks.json')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonCount(1)
        ->assertJsonPath('0.target.package_name', 'org.parkroadfellowship.leadership')
        ->assertJsonPath('0.target.sha256_cert_fingerprints', ['AA:BB']);

    $this
        ->get('/.well-known/apple-app-site-association')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('applinks.details.0.appIDs.0', 'TEAMID.leadership.parkroadfellowship.org')
        ->assertJsonPath('applinks.details.1.appIDs.0', 'TEAMID.app.parkroadfellowship.org');
});

it('puts the ulid named after the kind in the path and the rest in the query', function () {
    $base = rtrim((string) config('app.url'), '/') . '/open/leadership/' . tenant()->getTenantKey();

    expect(AppLink::for('leadership', ['kind' => 'requisition', 'ulids' => ['requisition' => 'R1', 'mission' => 'M1']]))
        ->toBe("{$base}/requisition/R1?mission=M1")
        ->and(AppLink::for('leadership', ['kind' => 'report', 'ulids' => []]))
        ->toBe("{$base}/report");
});

it('email action links use the open path', function () {
    $mission = Mission::factory()->create();

    $mail = new MissionApprovedNotification($mission)->toMail(Member::factory()->create());

    expect($mail->actionUrl)->toEndWith('/open/missions/' . tenant()->getTenantKey() . "/mission/{$mission->ulid}");
});

it('the fallback page shows store links', function () {
    config([
        'prf.app_links.apps.leadership.store_urls' => [
            'android' => 'https://play.example/app',
            'ios' => 'https://apps.example/app',
        ],
    ]);

    $this
        ->get('/open/leadership/' . tenant()->getTenantKey() . '/requisition/01ABC')
        ->assertOk()
        ->assertSee('https://play.example/app')
        ->assertSee('https://apps.example/app');
});

it('leaves a store link that is not https off the fallback page', function () {
    config([
        'prf.app_links.apps.leadership.store_urls' => [
            'android' => 'javascript:alert(1)',
            'ios' => 'https://apps.example/app',
        ],
    ]);

    $this
        ->get('/open/leadership/' . tenant()->getTenantKey() . '/requisition/01ABC')
        ->assertOk()
        ->assertDontSee('javascript:')
        ->assertSee('https://apps.example/app');
});

it('refuses to build a link without a tenant', function () {
    tenancy()->end();

    AppLink::for('leadership', ['kind' => 'report', 'ulids' => []]);
})->throws(LogicException::class);

it('leaves store links that are not https out of the mail', function () {
    config([
        'prf.app.app_stores.android.url' => 'javascript:alert(1)',
        'prf.app.app_stores.ios.url' => 'https://apps.example/app',
        'prf.app.app_stores.huawei.url' => 'data:text/html,x',
    ]);

    $reply = StudentEnquiryReply::factory()->create();

    // Anyone who is not a member (a student) still gets the store links.
    $mail = new StudentEnquiryReplyCreatedNotification($reply)->toMail((object) ['full_name' => 'Student']);
    $text = implode("\n", [...$mail->introLines, ...$mail->outroLines]) . $mail->actionUrl;

    expect($text)->toContain('https://apps.example/app')->not->toContain('javascript:')->not->toContain('data:');
});

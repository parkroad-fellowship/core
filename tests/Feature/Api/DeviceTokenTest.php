<?php

use App\Actions\Tenant\AddTenantMemberAction;
use App\Enums\PRFAppTopics;
use App\Jobs\Auth\LogoutJob;
use App\Models\APIClient;
use App\Models\Member;
use App\Models\User;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

function deskUser(array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    app(AddTenantMemberAction::class)->handle(tenant(), $user, 'member');

    return $user;
}

/**
 * @param  array<string, string>  $headers
 */
function signInFrom(User $user, string $deviceId, array $headers = []): string
{
    return postJson(
        route('api.auth.login'),
        [
            'email' => $user->email,
            'password' => 'password',
            'device_id' => $deviceId,
            'device_name' => "Desk {$deviceId}",
        ],
        [...tenantHeaders(tenant()), ...$headers],
    )
        ->assertOk()
        ->json('token');
}

/**
 * Signing in leaves the user on the web guard, which Sanctum checks before the bearer
 * token. Forget it so that the token alone authorises the next request.
 *
 * @return array<string, string>
 */
function bearerOnly(string $token): array
{
    app('auth')->forgetGuards();

    return [...tenantHeaders(tenant()), 'Authorization' => "Bearer {$token}"];
}

it('keeps the first phone signed in when a second phone signs in to the same desk', function () {
    $client = APIClient::factory()->create();
    $user = deskUser();
    $headers = ['X-PRF-App-ID' => $client->app_id];

    $first = signInFrom($user, 'phone-a', $headers);
    signInFrom($user, 'phone-b', $headers);

    expect($user->tokens()->pluck('name')->sort()->values()->all())->toBe([
        "auth_token:{$client->app_id}:phone-a",
        "auth_token:{$client->app_id}:phone-b",
    ]);

    getJson(route('api.auth.me'), bearerOnly($first))->assertOk();
});

it('replaces the token when the same phone signs in again', function () {
    $user = deskUser();

    $oldA = signInFrom($user, 'phone-a');
    $phoneB = signInFrom($user, 'phone-b');
    $newA = signInFrom($user, 'phone-a');

    getJson(route('api.auth.me'), bearerOnly($oldA))->assertUnauthorized();
    getJson(route('api.auth.me'), bearerOnly($newA))->assertOk();
    getJson(route('api.auth.me'), bearerOnly($phoneB))->assertOk();
});

it('replaces a token named the old way when the same phone signs in again', function () {
    $user = deskUser();
    $old = $user->createToken('auth_token:phone-a')->plainTextToken;
    $other = $user->createToken('auth_token:phone-b')->plainTextToken;

    signInFrom($user, 'phone-a');

    getJson(route('api.auth.me'), bearerOnly($old))->assertUnauthorized();
    getJson(route('api.auth.me'), bearerOnly($other))->assertOk();
});

it('keeps an old token whose name could belong to another phone', function () {
    $user = deskUser();
    // The old name of app "b" on device "c".
    $other = $user->createToken('auth_token:b:c')->plainTextToken;

    signInFrom($user, 'b:c');

    getJson(route('api.auth.me'), bearerOnly($other))->assertOk();
});

it('keeps apart phones whose app and device ids join to the same text', function () {
    $user = deskUser();
    $appA = APIClient::factory()->create(['app_id' => 'a']);
    $appAB = APIClient::factory()->create(['app_id' => 'a:b']);

    $first = signInFrom($user, 'b:c', ['X-PRF-App-ID' => $appA->app_id]);
    $second = signInFrom($user, 'c', ['X-PRF-App-ID' => $appAB->app_id]);

    getJson(route('api.auth.me'), bearerOnly($first))->assertOk();
    getJson(route('api.auth.me'), bearerOnly($second))->assertOk();
});

it('signs out this phone only', function () {
    $user = deskUser();

    $first = signInFrom($user, 'phone-a');
    $second = signInFrom($user, 'phone-b');

    postJson(route('api.auth.logout'), [], bearerOnly($first))->assertOk();

    getJson(route('api.auth.me'), bearerOnly($first))->assertUnauthorized();
    getJson(route('api.auth.me'), bearerOnly($second))->assertOk();
});

it("removes this phone's push token on sign-out", function () {
    $stored = [
        ['token' => 'x', 'app' => 'leadership_app'],
        ['token' => 'y', 'app' => 'leadership_app'],
    ];
    $user = deskUser(['fcm_tokens' => $stored]);
    $member = Member::factory()->for($user)->create(['fcm_tokens' => $stored]);

    $token = signInFrom($user, 'phone-a');

    postJson(
        route('api.auth.logout'),
        ['fcm_token' => 'x'],
        [...bearerOnly($token), 'X-PRF-App' => 'PRF-Leadership-1.0.0'],
    )->assertOk();

    $remaining = [['token' => 'y', 'app' => 'leadership_app']];

    expect($user->refresh()->fcm_tokens)->toEqual($remaining)->and($member->refresh()->fcm_tokens)->toEqual($remaining);
});

it("keeps another app's push token when the app is not named on sign-out", function () {
    $stored = [['token' => 'x', 'app' => 'leadership_app'], ['token' => 'x', 'app' => null]];
    $user = deskUser(['fcm_tokens' => $stored]);

    $token = signInFrom($user, 'phone-a');

    postJson(route('api.auth.logout'), ['fcm_token' => 'x'], bearerOnly($token))->assertOk();

    expect($user->refresh()->fcm_tokens)->toEqual([['token' => 'x', 'app' => 'leadership_app']]);
});

it('removes a push token from the stored list, not from a stale copy', function () {
    $user = deskUser([
        'fcm_tokens' => [['token' => 'x', 'app' => 'leadership_app'], ['token' => 'y', 'app' => 'leadership_app']],
    ]);
    $stale = User::query()->findOrFail($user->id);

    // Another phone signed out after this copy was read.
    $user->update(['fcm_tokens' => [['token' => 'y', 'app' => 'leadership_app']]]);

    LogoutJob::dispatchSync($stale, 'y', PRFAppTopics::LEADERSHIP_APP);

    expect($user->refresh()->fcm_tokens)->toEqual([]);
});

it('refuses sign-in without a device id', function () {
    $user = deskUser();

    postJson(route('api.auth.login'), ['email' => $user->email, 'password' => 'password'], tenantHeaders(tenant()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('device_id');
});

<?php

use App\Actions\Tenant\AddTenantMemberAction;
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

    signInFrom($user, 'phone-a');
    signInFrom($user, 'phone-b');
    signInFrom($user, 'phone-a');

    expect($user->tokens()->count())->toBe(2);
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

it('refuses sign-in without a device id', function () {
    $user = deskUser();

    postJson(route('api.auth.login'), ['email' => $user->email, 'password' => 'password'], tenantHeaders(tenant()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('device_id');
});

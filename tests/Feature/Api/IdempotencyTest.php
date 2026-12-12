<?php

use App\Models\Church;
use App\Models\Department;
use App\Models\IdempotencyKey;

function idempotencyHeader(string $key): array
{
    return ['Idempotency-Key' => $key];
}

function departmentsPath(): string
{
    return ltrim(route('api.departments.store', absolute: false), '/');
}

function idempotencyRow(array $overrides = []): IdempotencyKey
{
    return IdempotencyKey::query()->forceCreate([
        'key' => 'key-1',
        'method' => 'POST',
        'path' => departmentsPath(),
        'locked_until' => now()->addMinutes(5),
        ...$overrides,
    ]);
}

it('replays the first response and creates one record', function () {
    $client = actingAsTenantUser();
    $send = fn() => $client->postJson(route('api.departments.store'), ['name' => 'Choir'], idempotencyHeader('key-1'));

    $first = $send()->assertSuccessful()->assertHeaderMissing('Idempotent-Replayed');
    $second = $send()->assertStatus($first->status())->assertHeader('Idempotent-Replayed', 'true');

    expect($second->json('data.ulid'))
        ->toBe($first->json('data.ulid'))
        ->and(Department::query()->where('name', 'Choir')->count())
        ->toBe(1);
});

it('answers 409 while the first request is still running', function () {
    $tenant = createOrGetTenant();
    $user = tenantUser($tenant);
    idempotencyRow(['user_id' => $user->id]);

    test()
        ->actingAs($user)
        ->withHeaders(tenantHeaders($tenant))
        ->postJson(route('api.departments.store'), ['name' => 'Choir'], idempotencyHeader('key-1'))
        ->assertConflict()
        ->assertJsonPath('code', 'idempotency_key_in_progress');

    expect(Department::query()->where('name', 'Choir')->exists())->toBeFalse();
});

it('takes over a key whose first request died', function () {
    $tenant = createOrGetTenant();
    $user = tenantUser($tenant);
    idempotencyRow(['user_id' => $user->id, 'locked_until' => now()->subSecond()]);

    test()
        ->actingAs($user)
        ->withHeaders(tenantHeaders($tenant))
        ->postJson(route('api.departments.store'), ['name' => 'Choir'], idempotencyHeader('key-1'))
        ->assertSuccessful();

    expect(IdempotencyKey::query()->sole()->status)->not->toBeNull();
});

it('does not store a validation failure', function () {
    $client = actingAsTenantUser();

    $client
        ->postJson(route('api.departments.store'), [], idempotencyHeader('key-1'))
        ->assertJsonValidationErrors('name');

    expect(IdempotencyKey::query()->count())->toBe(0);

    $client
        ->postJson(route('api.departments.store'), ['name' => 'Choir'], idempotencyHeader('key-1'))
        ->assertSuccessful()
        ->assertHeaderMissing('Idempotent-Replayed');

    expect(IdempotencyKey::query()->count())->toBe(1);
});

it('keeps keys apart per user', function () {
    $tenant = createOrGetTenant();

    foreach (['Choir', 'Ushering'] as $name) {
        app('auth')->forgetGuards();

        test()
            ->actingAs(tenantUser($tenant))
            ->withHeaders(tenantHeaders($tenant))
            ->postJson(route('api.departments.store'), ['name' => $name], idempotencyHeader('key-1'))
            ->assertSuccessful()
            ->assertHeaderMissing('Idempotent-Replayed');
    }

    expect(Department::query()->whereIn('name', ['Choir', 'Ushering'])->count())->toBe(2);
});

it('refuses a key reused on another path', function () {
    $client = actingAsTenantUser();

    $client
        ->postJson(route('api.departments.store'), ['name' => 'Choir'], idempotencyHeader('key-1'))
        ->assertSuccessful();

    $churches = Church::query()->count();

    $client
        ->postJson(route('api.churches.store'), ['name' => 'Choir'], idempotencyHeader('key-1'))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'idempotency_key_reused');

    expect(Church::query()->count())->toBe($churches);
});

it('refuses a key that is too long', function () {
    actingAsTenantUser()
        ->postJson(route('api.departments.store'), ['name' => 'Choir'], idempotencyHeader(str_repeat('a', 65)))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'idempotency_key_invalid');

    expect(Department::query()->where('name', 'Choir')->exists())->toBeFalse();
});

it('prunes keys older than 7 days', function () {
    $user = tenantUser(createOrGetTenant());
    idempotencyRow(['user_id' => $user->id, 'key' => 'old', 'created_at' => now()->subDays(8)]);
    idempotencyRow(['user_id' => $user->id, 'key' => 'recent', 'created_at' => now()->subDays(6)]);

    $this->artisan('prf:idempotency:prune')->assertSuccessful();

    expect(IdempotencyKey::query()->pluck('key')->all())->toBe(['recent']);
});

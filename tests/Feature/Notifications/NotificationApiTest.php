<?php

use App\Models\Member;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;

beforeEach(function () {
    $tenant = createOrGetTenant();
    $this->user = tenantUser($tenant);
    $this->member = Member::factory()->create();
    $this->member->forceFill(['user_id' => $this->user->id])->saveQuietly();

    // Onboarding the member may have stored notifications of its own.
    DatabaseNotification::query()->delete();

    $this->actingAs($this->user)->withHeaders(tenantHeaders($tenant));
});

function storedNotification(Member|User $notifiable, array $attributes = [], array $ulids = []): DatabaseNotification
{
    return DatabaseNotification::query()->forceCreate([
        'id' => (string) Str::uuid(),
        'type' => 'test',
        'notifiable_type' => $notifiable->getMorphClass(),
        'notifiable_id' => $notifiable->getKey(),
        'tenant_id' => tenant()->getTenantKey(),
        'data' => [
            'type' => 'new_mission',
            'title' => 'Title',
            'body' => 'Body',
            'target' => ['kind' => 'mission', 'ulids' => $ulids],
        ],
        ...$attributes,
    ]);
}

it('lists my notifications newest first with the unread count', function () {
    $older = storedNotification($this->member, ['created_at' => now()->subDay(), 'tenant_id' => null]);
    $newer = storedNotification($this->user, ['created_at' => now(), 'read_at' => now()]);
    // The same user's row from another tenant, or from the central app.
    storedNotification($this->user, ['tenant_id' => (string) Str::ulid()]);
    storedNotification($this->user, ['tenant_id' => null]);

    $response = $this
        ->getJson(route('api.notifications.index'))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $newer->id)
        ->assertJsonPath('data.1.id', $older->id)
        ->assertJsonPath('data.0.type', 'new_mission')
        ->assertJsonPath('meta.unread_count', 1);

    expect($response->getContent())->toContain('"ulids":{}');
});

it('marks one read', function () {
    $row = storedNotification($this->member);
    $other = storedNotification($this->member);

    $this->postJson(route('api.notifications.read', ['id' => $row->id]))->assertOk();

    expect($row->fresh()->read_at)->not->toBeNull()->and($other->fresh()->read_at)->toBeNull();
});

it('marks all read', function () {
    $mine = storedNotification($this->member);
    $user = storedNotification($this->user);
    $elsewhere = storedNotification($this->user, ['tenant_id' => (string) Str::ulid()]);
    $theirs = storedNotification(Member::factory()->create());

    $this->postJson(route('api.notifications.read-all'))->assertNoContent();

    expect($mine->fresh()->read_at)
        ->not->toBeNull()->and($user->fresh()->read_at)
        ->not->toBeNull()->and($elsewhere->fresh()->read_at)->toBeNull()->and($theirs->fresh()->read_at)->toBeNull();
});

it('cannot read another user\'s notification', function () {
    $theirs = storedNotification(Member::factory()->create());

    $this->postJson(route('api.notifications.read', ['id' => $theirs->id]))->assertNotFound();

    expect($theirs->fresh()->read_at)->toBeNull();
});

<?php

use App\Events\StudentEnquiry\StudentEnquiryCreated;
use App\Filament\Resources\Users\UserResource;
use App\Livewire\TenantDatabaseNotifications;
use App\Models\AppSetting;
use App\Models\Member;
use App\Models\Student;
use App\Models\StudentEnquiry;
use App\Rules\Media\TemporaryUploadPath;
use App\Tenancy\Listeners\LoadTenantSettings;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

it('treats an account that also belongs to another tenant as shared', function () {
    $tenant = createOrGetTenant();
    $other = createTenant();

    $own = tenantUser($tenant, ['member']);
    $shared = tenantUser($tenant, ['member']);
    $shared->tenants()->attach($other->id, ['role' => 'member']);
    initTenancy($tenant);

    expect(UserResource::isSharedAccount($own))->toBeFalse()->and(UserResource::isSharedAccount($shared))->toBeTrue();
});

it('refuses upload paths that leave the temporary disk', function (string $path, bool $passes) {
    $validator = Validator::make(['path' => $path], ['path' => [new TemporaryUploadPath()]]);

    expect($validator->passes())->toBe($passes);
})->with([
    'plain' => ['uploads/recording.m4a', true],
    'dots in a name' => ['uploads/notes..final.pdf', true],
    'parent directory' => ['../prf-media/1/photo.jpg', false],
    'nested parent' => ['uploads/../../photo.jpg', false],
    'encoded parent' => ['uploads/%2e%2e%2fphoto.jpg', false],
    'backslash' => ['uploads\\..\\photo.jpg', false],
]);

it('keeps another tenant notifications out of the admin bell', function () {
    $tenant = createOrGetTenant();
    $other = createTenant();
    $user = tenantUser($tenant, ['member']);
    test()->actingAs($user);

    foreach ([$tenant, $other] as $owner) {
        initTenancy($owner);
        $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'filament',
            'tenant_id' => $owner->id,
            'data' => ['format' => 'filament', 'title' => $owner->id],
        ]);
    }

    initTenancy($tenant);

    expect(
        new TenantDatabaseNotifications()
            ->getNotificationsQuery()
            ->pluck('tenant_id')
            ->all(),
    )->toBe([$tenant->id]);
});

it('only lets the asking student or an entitled member listen to an enquiry', function () {
    Event::fake([StudentEnquiryCreated::class]);
    $tenant = createOrGetTenant();
    $asker = tenantUser($tenant, ['student']);
    $classmate = tenantUser($tenant, ['student']);
    $member = tenantUser($tenant, ['member']);
    Member::factory()->create(['user_id' => $member->id]);

    $enquiry = StudentEnquiry::factory()->create([
        'student_id' => Student::factory()->create(['user_id' => $asker->id])->id,
    ]);

    $listen = Broadcast::getChannels()['App.Models.StudentEnquiry.{ulid}'];

    expect($listen($asker, $enquiry->ulid))
        ->toBeTrue()
        ->and($listen($member, $enquiry->ulid))
        ->toBeTrue()
        ->and($listen($classmate, $enquiry->ulid))
        ->toBeFalse();
});

it('puts the central settings back when tenancy ends', function () {
    $tenant = createOrGetTenant();
    tenancy()->end();
    app()->forgetInstance(LoadTenantSettings::CENTRAL_SETTINGS);
    config(['prf.app.global_group' => 'Central']);

    initTenancy($tenant);
    AppSetting::set('general.global_group', 'Theirs');
    tenancy()->end();
    initTenancy($tenant);

    expect(config('prf.app.global_group'))->toBe('Theirs');

    tenancy()->end();

    expect(config('prf.app.global_group'))->toBe('Central');
});

it('refuses to import members without naming a tenant', function () {
    $this
        ->artisan('prf:members:import', ['file' => 'members.xlsx'])
        ->expectsOutputToContain('--tenant')
        ->assertFailed();
});

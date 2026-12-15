<?php

it('turns mission reminders off and back on', function () {
    $request = actingAsTenantUser(['member']);
    $user = auth()->user();

    $request->postJson(route('api.auth.update-profile'), [
        'mission_reminders' => false,
    ])->assertOk()->assertJsonPath('data.mission_reminders', false);

    expect($user->refresh()->mission_reminders)->toBeFalse();

    $request->postJson(route('api.auth.update-profile'), [
        'mission_reminders' => true,
    ])->assertOk()->assertJsonPath('data.mission_reminders', true);

    expect($user->refresh()->mission_reminders)->toBeTrue();
});

it('leaves mission reminders alone when not sent', function () {
    $request = actingAsTenantUser(['member']);
    $user = auth()->user();
    $user->update(['mission_reminders' => false]);

    $request->postJson(route('api.auth.update-profile'), [
        'timezone' => 'Africa/Kampala',
    ])->assertOk()->assertJsonPath('data.mission_reminders', false);

    expect($user->refresh()->mission_reminders)->toBeFalse();
});

it('refuses a non-boolean mission_reminders', function () {
    actingAsTenantUser(['member'])->postJson(route('api.auth.update-profile'), [
        'mission_reminders' => 'often',
    ])->assertJsonValidationErrors('mission_reminders');
});

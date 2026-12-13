<?php

use App\Models\User;

it('takes a push token from whoever held it when another registers it', function () {
    $entry = ['token' => 'phone-1', 'app' => 'leadership_app'];
    $other = ['token' => 'phone-2', 'app' => 'leadership_app'];
    $previous = User::factory()->create(['fcm_tokens' => [$entry, $other]]);
    $next = User::factory()->create(['fcm_tokens' => []]);

    $next->update(['fcm_tokens' => [$entry]]);

    expect($previous->fresh()->fcm_tokens)->toBe([$other]);
    expect($next->fresh()->fcm_tokens)->toBe([$entry]);
});

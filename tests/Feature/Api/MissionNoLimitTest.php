<?php

use App\Models\Mission;

it('asks for no more people on a mission with no limit', function () {
    $mission = Mission::factory()->create(['capacity' => null]);

    expect($mission->mission_subscriptions_needed)->toBe(0);
});

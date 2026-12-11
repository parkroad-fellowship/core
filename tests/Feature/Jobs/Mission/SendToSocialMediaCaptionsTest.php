<?php

use App\AI\Prompts\SocialMediaCaptionsPrompt;
use App\Models\Mission;

it('builds the caption prompt for a mission', function () {
    $mission = Mission::factory()->create();

    $prompt = SocialMediaCaptionsPrompt::for($mission);

    expect($prompt->feature)
        ->toBe('social_media_captions')
        ->and($prompt->userPrompt)
        ->toContain("School: {$mission->school->name}")
        ->toContain("Mission Type: {$mission->missionType->name}");
});

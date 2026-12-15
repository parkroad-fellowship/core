<?php

use App\Enums\PRFActiveStatus;
use App\Models\SchoolTerm;

it('updates a school term with the status the apps send', function () {
    $term = SchoolTerm::factory()->create();

    actingAsTenantUser()->putJson(route('api.school-terms.update', $term->ulid), [
        'name' => 'Term 1',
        'year' => 2027,
        'is_active' => PRFActiveStatus::INACTIVE->value,
    ])->assertSuccessful();

    expect($term->fresh()->is_active)->toBe(PRFActiveStatus::INACTIVE);
});

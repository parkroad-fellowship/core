<?php

use App\Models\School;
use App\Models\SchoolContact;
use Illuminate\Support\Facades\Http;

beforeEach(fn() => Http::fake());

it('says which school each listed contact belongs to', function () {
    actingAsTenantUser();
    $contacts = SchoolContact::factory()->count(2)->create(['school_id' => School::factory()->create()->id]);

    $this
        ->getJson(route('api.school-contacts.index'))
        ->assertOk()
        ->assertJsonPath('data.0.school.ulid', $contacts->first()->school->ulid)
        ->assertJsonPath('data.1.school.ulid', $contacts->first()->school->ulid);
});

it('says which school a contact belongs to inside the school', function () {
    actingAsTenantUser();
    $school = School::factory()->create();
    SchoolContact::factory()->create(['school_id' => $school->id]);

    $this
        ->getJson(route('api.schools.show', ['ulid' => $school->ulid, 'include' => 'schoolContacts']))
        ->assertOk()
        ->assertJsonPath('data.school_contacts.0.school.ulid', $school->ulid);
});

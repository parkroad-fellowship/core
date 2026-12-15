<?php

use App\Http\Resources\Member\Resource;
use App\Models\Department;
use App\Models\Gift;
use App\Models\Member;

it('sends the departments and gifts a member is loaded with', function () {
    $member = Member::factory()->create();
    $department = Department::factory()->create();
    $gift = Gift::factory()->create();
    $member->departments()->attach($department);
    $member->gifts()->attach($gift);

    $sent = Resource::make($member->load(['departments', 'gifts']))
        ->response()
        ->getData(true)['data'];

    expect($sent['departments'][0]['ulid'])->toBe($department->ulid);
    expect($sent['gifts'][0]['ulid'])->toBe($gift->ulid);
});

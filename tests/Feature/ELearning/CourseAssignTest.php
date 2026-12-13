<?php

use App\Enums\PRFCompletionStatus;
use App\Models\Course;
use App\Models\CourseGroup;
use App\Models\CourseMember;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;

function enrolledMemberIds(Course $course): array
{
    return CourseMember::query()->where('course_id', $course->id)->orderBy('member_id')->pluck('member_id')->all();
}

it('reports progress for a course', function () {
    $request = actingAsTenantUser(['missions secretary']);
    $course = Course::factory()->create();
    $amina = Member::factory()->create(['first_name' => 'Amina', 'last_name' => 'Otieno']);
    $brian = Member::factory()->create(['first_name' => 'Brian', 'last_name' => 'Kamau']);

    CourseMember::factory()->create([
        'course_id' => $course->id,
        'member_id' => $brian->id,
        'percent_complete' => 25,
    ]);
    CourseMember::factory()->create([
        'course_id' => $course->id,
        'member_id' => $amina->id,
        'percent_complete' => 100,
        'completion_status' => PRFCompletionStatus::COMPLETE,
    ]);

    $request
        ->getJson(route('api.courses.progress', ['ulid' => $course->ulid]))
        ->assertOk()
        ->assertJsonPath('data.enrolled', 2)
        ->assertJsonPath('data.finished', 1)
        ->assertJsonPath('data.average_percent', 62.5)
        ->assertJsonPath('data.members.0.ulid', $amina->ulid)
        ->assertJsonPath('data.members.0.full_name', 'Amina Otieno')
        ->assertJsonPath('data.members.0.status', PRFCompletionStatus::COMPLETE->value)
        ->assertJsonPath('data.members.0.percent', 100)
        ->assertJsonPath('data.members.1.percent', 25);
});

it('assigns to chosen members once each', function () {
    $request = actingAsTenantUser(['missions secretary']);
    $course = Course::factory()->create();
    [$enrolled, $removed, $new] = Member::factory()->count(3)->create()->all();
    CourseMember::factory()->create([
        'course_id' => $course->id,
        'member_id' => $enrolled->id,
        'percent_complete' => 40,
    ]);
    CourseMember::factory()->create(['course_id' => $course->id, 'member_id' => $removed->id])->delete();
    $route = route('api.courses.assign', ['ulid' => $course->ulid]);
    $body = ['member_ulids' => [$enrolled->ulid, $removed->ulid, $new->ulid]];

    $request->postJson($route, $body)->assertOk()->assertJsonPath('data.enrolled', 3);
    $request->postJson($route, $body)->assertOk()->assertJsonPath('data.enrolled', 3);

    expect(enrolledMemberIds($course))
        ->toBe(collect([$enrolled->id, $removed->id, $new->id])->sort()->values()->all())
        ->and(CourseMember::query()->where('member_id', $enrolled->id)->value('percent_complete'))
        ->toEqual(40.0);
});

it('assigns to every member of a group', function () {
    $request = actingAsTenantUser(['missions secretary']);
    $course = Course::factory()->create();
    $group = Group::factory()->create();
    [$first, $second, $left, $outsider] = Member::factory()->count(4)->create()->all();

    foreach ([$first, $second] as $member) {
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $member->id]);
    }

    GroupMember::factory()->create([
        'group_id' => $group->id,
        'member_id' => $left->id,
        'end_date' => now()->subDay()->toDateString(),
    ]);

    $request
        ->postJson(route('api.courses.assign', ['ulid' => $course->ulid]), ['group_ulid' => $group->ulid])
        ->assertOk()
        ->assertJsonPath('data.enrolled', 2);

    expect(enrolledMemberIds($course))
        ->toBe(collect([$first->id, $second->id])->sort()->values()->all())
        ->and(CourseGroup::query()->where(['course_id' => $course->id, 'group_id' => $group->id])->count())
        ->toBe(1);
});

it('leaves out a group member whose place has not started', function () {
    $request = actingAsTenantUser(['missions secretary']);
    $course = Course::factory()->create();
    $group = Group::factory()->create();
    [$current, $joining] = Member::factory()->count(2)->create()->all();
    GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $current->id]);
    GroupMember::factory()->create([
        'group_id' => $group->id,
        'member_id' => $joining->id,
        'start_date' => now()->addMonth()->toDateString(),
        'end_date' => null,
    ]);

    $request
        ->postJson(route('api.courses.assign', ['ulid' => $course->ulid]), ['group_ulid' => $group->ulid])
        ->assertOk()
        ->assertJsonPath('data.enrolled', 1);

    expect(enrolledMemberIds($course))->toBe([$current->id]);
});

it('refuses a member assigning', function () {
    $request = actingAsTenantUser(['member']);
    $course = Course::factory()->create();
    $member = Member::factory()->create();

    $request->postJson(route('api.courses.assign', ['ulid' => $course->ulid]), ['member_ulids' => [
        $member->ulid,
    ]])->assertForbidden();

    expect(enrolledMemberIds($course))->toBe([]);
});

it('refuses an empty assignment', function () {
    $request = actingAsTenantUser(['missions secretary']);
    $course = Course::factory()->create();

    $request
        ->postJson(route('api.courses.assign', ['ulid' => $course->ulid]), [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['group_ulid', 'member_ulids']);
});

it('refuses a member or group from another tenant', function () {
    $request = actingAsTenantUser(['missions secretary']);
    $course = Course::factory()->create();
    $own = tenancy()->tenant;
    initTenancy(createTenant());
    $foreignGroup = Group::factory()->create();
    $foreignMember = Member::factory()->create();
    initTenancy($own);

    $request
        ->postJson(route('api.courses.assign', ['ulid' => $course->ulid]), [
            'group_ulid' => $foreignGroup->ulid,
            'member_ulids' => [$foreignMember->ulid],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['group_ulid', 'member_ulids.0']);
});

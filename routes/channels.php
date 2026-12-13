<?php

use App\Models\Group;
use App\Models\Member;
use App\Models\StudentEnquiry;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::routes(['middleware' => 'auth:sanctum']);

Broadcast::channel('App.Models.User.{ulid}', function ($user, $ulid) {
    return $user->ulid === $ulid;
});
/*
 * This route has no tenant, so a tenant record is looked up inside each of the user's tenants, where
 * RLS lets it be read. $check returns null when the record is not in that tenant.
 */
$withinUserTenants = function (User $user, Closure $check): bool {
    foreach ($user->tenants as $tenant) {
        $allowed = $tenant->run(fn(): ?bool => $check());

        if ($allowed !== null) {
            return $allowed;
        }
    }

    return false;
};

// The student who asked, or a member of that organisation who may read enquiries.
Broadcast::channel('App.Models.StudentEnquiry.{ulid}', fn(
    User $user,
    string $ulid,
): bool => $withinUserTenants($user, function () use ($user, $ulid): ?bool {
    $enquiry = StudentEnquiry::query()->where('ulid', $ulid)->first();

    if (!$enquiry) {
        return null;
    }

    if ($enquiry->student?->user_id === $user->getKey()) {
        return true;
    }

    // Students hold the view permission too, so membership is checked as well.
    $user->unsetRelation('roles')->unsetRelation('permissions');

    return (
        Member::query()->where('user_id', $user->getKey())->exists() && $user->can(StudentEnquiry::permission('view'))
    );
}));

// A user can receive announcements via the group if they are a member of that group
Broadcast::channel('App.Models.Group.{ulid}', fn(
    User $user,
    string $ulid,
): bool => $withinUserTenants($user, function () use ($user, $ulid): ?bool {
    $group = Group::query()->where('ulid', $ulid)->first();

    return $group ? $user->groupMembers()->where('group_id', $group->id)->exists() : null;
}));

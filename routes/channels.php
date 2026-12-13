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
// The student who asked, or a member of that organisation who may read enquiries. This route has no
// tenant, so the enquiry is looked up inside each of the user's tenants, where RLS lets it be read.
Broadcast::channel('App.Models.StudentEnquiry.{ulid}', function (User $user, string $ulid): bool {
    foreach ($user->tenants as $tenant) {
        $allowed = $tenant->run(function () use ($user, $ulid): ?bool {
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
                Member::query()->where('user_id', $user->getKey())->exists()
                && $user->can(StudentEnquiry::permission('view'))
            );
        });

        if ($allowed !== null) {
            return $allowed;
        }
    }

    return false;
});

// A user can receive announcements via the group if they are a member of that group
Broadcast::channel('App.Models.Group.{ulid}', function ($user, $ulid) {
    return $user
        ->groupMembers()
        ->where('group_id', Group::query()->where('ulid', $ulid)->limit(1)->select('id'))
        ->exists();
});

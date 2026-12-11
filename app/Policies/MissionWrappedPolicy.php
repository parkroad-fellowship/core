<?php

namespace App\Policies;

use App\Models\Member;
use App\Models\MissionWrapped;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class MissionWrappedPolicy extends BasePolicy
{
    protected string $modelClass = MissionWrapped::class;

    public function view(User $user, Model $model): bool
    {
        return (
            parent::view($user, $model)
            && $model instanceof MissionWrapped
            && ($this->owns($user, $model) || $user->can(MissionWrapped::permission('viewAll')))
        );
    }

    /** `viewAll` does not lift this: only the owner (or a super admin) deletes. */
    public function delete(User $user, Model $model): bool
    {
        return parent::delete($user, $model) && $model instanceof MissionWrapped && $this->owns($user, $model);
    }

    /** Own member, or anyone holding viewAll. A user with no member record owns nothing. */
    public function forMember(User $user, Member $member): bool
    {
        return $user->member?->is($member) === true || $user->can(MissionWrapped::permission('viewAll'));
    }

    /** Compares ids so the record's `member` relation is never loaded (it would leak into the response). */
    private function owns(User $user, MissionWrapped $wrapped): bool
    {
        $memberId = $user->member?->id;

        return $memberId !== null && (int) $memberId === (int) $wrapped->member_id;
    }
}

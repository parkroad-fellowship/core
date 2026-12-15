<?php

namespace App\Policies;

use App\Enums\PRFEntryType;
use App\Models\AllocationEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AllocationEntryPolicy extends BasePolicy
{
    protected string $modelClass = AllocationEntry::class;

    /**
     * A credit is money received, so removing one takes the same right as recording it.
     */
    public function delete(User $user, Model $model): bool
    {
        if (!parent::delete($user, $model)) {
            return false;
        }

        return (
            !($model instanceof AllocationEntry && $model->entry_type === PRFEntryType::CREDIT)
            || $user->can('record money received')
        );
    }
}

<?php

namespace App\Policies;

use App\Models\ReportSummary;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class ReportSummaryPolicy extends BasePolicy
{
    protected string $modelClass = ReportSummary::class;

    /**
     * A summary repeats what its record says, so reading it needs the right to open that record.
     */
    public function view(User $user, Model $model): bool
    {
        return (
            parent::view($user, $model)
            && $model instanceof ReportSummary
            && $model->summarizable !== null
            && $user->can('view', $model->summarizable)
        );
    }
}
